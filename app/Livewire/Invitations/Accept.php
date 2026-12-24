<?php

namespace App\Livewire\Invitations;

use App\Actions\Invitations\AcceptInvitation;
use App\Enums\SchoolRole;
use App\Exceptions\InvalidInvitationException;
use App\Http\Controllers\ShowInvitationController;
use App\Http\Middleware\EnsureSessionVersionIsCurrent;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Support\ClientNetwork;
use App\Support\MobileNumber;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read Invitation|null $invitation
 * @property-read string $state
 * @property-read string $maskedChannelContact
 */
#[Layout('layouts::auth.card')]
#[Title('Accept invitation')]
class Accept extends Component
{
    public string $name = '';

    public string $confirm_mobile = '';

    public string $password = '';

    public string $password_confirmation = '';

    public bool $terms = false;

    /** Opaque session-map slot isolating this tab's pending invitation token from other open tabs. */
    #[Locked]
    public string $tokenSlot = '';

    /** Invitation ULID captured on mount so cross-tab session changes can never submit the wrong invitation. */
    #[Locked]
    public ?string $expectedInvitationId = null;

    private bool $invitationLoaded = false;

    private ?Invitation $resolvedInvitation = null;

    /**
     * Bind this component instance to its per-tab invitation slot and prefill state.
     */
    public function mount(): void
    {
        $querySlot = request()->query('slot');

        if (is_string($querySlot) && preg_match('/^[A-Za-z0-9]{16,64}\z/', $querySlot) === 1) {
            $this->tokenSlot = $querySlot;
        }

        $invitation = $this->invitation;

        if (! $invitation instanceof Invitation || $this->state === 'invalid') {
            $this->forgetCurrentSlot();

            return;
        }

        $this->expectedInvitationId = $invitation->id;

        if ($this->state === 'create_account') {
            $this->name = $invitation->name;
        } elseif ($this->state === 'must_login') {
            session()->put('url.intended', route('invitations.accept', ['slot' => $this->tokenSlot]));
        }
    }

    /**
     * Handle Case A: register a new user under the invitation's verified contact and accept the invitation.
     */
    public function registerAndAccept(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->hasRemainingAttemptRateLimit()) {
            $this->reset('password', 'password_confirmation');

            return;
        }

        if ($this->state !== 'create_account') {
            $this->reset('password', 'password_confirmation');

            if ($this->state === 'invalid') {
                $this->invalidateSessionInvitation();

                return;
            }

            $this->hitAttemptRateLimit();
            $this->addError('invitation', __('Please sign in with the invited account to accept this invitation.'));

            return;
        }

        $tokenHash = $this->currentSessionTokenHash();

        if ($tokenHash === null) {
            $this->invalidateSessionInvitation();

            return;
        }

        $this->name = trim($this->name);

        // Validate cheap local fields before consuming a rate-limit token so form typos don't lock out onboarding.
        try {
            /** @var array{name: string, password: string, terms: bool} $validated */
            $validated = $this->validate([
                'name' => ['bail', 'required', 'string', 'max:255', 'regex:'.User::SAFE_NAME_REGEX],
                'password' => ['bail', 'required', 'string', 'confirmed'],
                'terms' => ['accepted'],
            ]);
        } catch (ValidationException $e) {
            $this->reset('password', 'password_confirmation');

            throw $e;
        }

        // Consume a rate-limit token BEFORE AcceptInvitation runs HIBP uncompromised() checks once outside DB locks.
        $this->hitAttemptRateLimit();

        try {
            $result = $acceptInvitation->handleByTokenHash($tokenHash, null, [
                'name' => $validated['name'],
                'password' => $validated['password'],
                'terms' => (bool) $validated['terms'],
            ]);
        } catch (InvalidInvitationException) {
            $this->invalidateSessionInvitation();

            return;
        } catch (ValidationException $e) {
            $this->reset('password', 'password_confirmation');

            throw $e;
        } catch (UniqueConstraintViolationException) {
            $this->reset('password', 'password_confirmation');
            $this->addError('invitation', __('You already have an account. Log in to accept.'));

            return;
        }

        $this->reset('password', 'password_confirmation');

        Auth::login($result['user']);
        session()->regenerate();
        $this->forgetCurrentSlot();

        $this->redirectRoute('dashboard', ['school' => $result['school']->id]);
    }

    /**
     * Handle Case C: accept a pending invitation as the authenticated matching user.
     */
    public function acceptExisting(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->hasRemainingAttemptRateLimit()) {
            return;
        }

        $currentUser = auth()->user();

        if ($this->state !== 'existing_logged_in' || ! $currentUser instanceof User) {
            $this->hitAttemptRateLimit();

            if ($this->state === 'invalid') {
                $this->invalidateSessionInvitation();

                return;
            }

            $this->addError('invitation', __('You are not signed in with the invited account.'));

            return;
        }

        // Only hit the per-slot limiter for valid authenticated accepts so shared school Wi-Fi/NAT doesn't self-DoS.
        $this->hitAttemptRateLimit(includeNetwork: false);

        $tokenHash = $this->currentSessionTokenHash();

        if ($tokenHash === null) {
            $this->invalidateSessionInvitation();

            return;
        }

        $wasUnverified = $currentUser->email_verified_at === null || $currentUser->mobile_verified_at === null;
        $currentSessionId = session()->getId();

        try {
            $result = $acceptInvitation->handleByTokenHash(
                tokenHash: $tokenHash,
                actingUser: $currentUser,
                exceptSessionId: $currentSessionId,
            );
        } catch (InvalidInvitationException) {
            $this->invalidateSessionInvitation();

            return;
        }

        if ($wasUnverified) {
            session()->regenerate();
        }

        // Acceptance may bump session_version to sign out the account's other sessions; keep this one signed in.
        session()->put(EnsureSessionVersionIsCurrent::SESSION_KEY, $result['user']->session_version);

        $this->forgetCurrentSlot();

        $this->redirectRoute('dashboard', ['school' => $result['school']->id]);
    }

    /**
     * Handle single-school mobile-only parent password recovery with full mobile confirmation.
     */
    public function resetPasswordWithRecovery(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->hasRemainingAttemptRateLimit()) {
            $this->reset('password', 'password_confirmation');

            return;
        }

        if ($this->state !== 'mobile_recovery') {
            $this->reset('password', 'password_confirmation');

            if ($this->state === 'invalid') {
                $this->invalidateSessionInvitation();

                return;
            }

            $this->hitAttemptRateLimit();
            $this->addError('invitation', __('This invitation is not eligible for password recovery.'));

            return;
        }

        $tokenHash = $this->currentSessionTokenHash();

        if ($tokenHash === null) {
            $this->invalidateSessionInvitation();

            return;
        }

        $this->confirm_mobile = trim($this->confirm_mobile);

        // Validate cheap local fields before consuming a rate-limit token so form typos don't burn attempts.
        try {
            /** @var array{confirm_mobile: string, password: string} $validated */
            $validated = $this->validate([
                'confirm_mobile' => ['bail', 'required', 'string'],
                'password' => ['bail', 'required', 'string', 'confirmed'],
            ]);
        } catch (ValidationException $e) {
            $this->reset('password', 'password_confirmation');

            throw $e;
        }

        // Consume a rate-limit token BEFORE AcceptInvitation runs HIBP uncompromised() checks once outside DB locks.
        $this->hitAttemptRateLimit();

        try {
            $acceptInvitation->handleByTokenHash(
                tokenHash: $tokenHash,
                actingUser: null,
                newAccountInput: null,
                recoveryInput: [
                    'confirm_mobile' => $validated['confirm_mobile'],
                    'password' => $validated['password'],
                ],
            );
        } catch (InvalidInvitationException) {
            $this->invalidateSessionInvitation();

            return;
        } catch (ValidationException $e) {
            $this->reset('password', 'password_confirmation');

            throw $e;
        }

        $this->reset('confirm_mobile', 'password', 'password_confirmation');

        Auth::logout();
        $this->forgetCurrentSlot();
        session()->invalidate();
        session()->regenerateToken();
        session()->flash('status', __('Your password has been reset. Please log in with your new password.'));

        $this->redirectRoute('login');
    }

    /**
     * Resolve the currently pending invitation from the session token, if valid and active.
     */
    #[Computed]
    public function invitation(): ?Invitation
    {
        if ($this->invitationLoaded) {
            return $this->resolvedInvitation;
        }

        $this->invitationLoaded = true;
        $tokenHash = $this->currentSessionTokenHash();

        if ($tokenHash === null) {
            $this->resolvedInvitation = null;

            return null;
        }

        $invitation = Invitation::findPendingByTokenHash($tokenHash);

        if (! $invitation instanceof Invitation) {
            $this->resolvedInvitation = null;

            return null;
        }

        if ($this->expectedInvitationId !== null && $invitation->id !== $this->expectedInvitationId) {
            $this->resolvedInvitation = null;

            return null;
        }

        $invitation->loadMissing('school');

        if (! ($invitation->school instanceof School) || ! $invitation->school->isActive()) {
            $this->resolvedInvitation = null;

            return null;
        }

        $this->resolvedInvitation = $invitation;

        return $this->resolvedInvitation;
    }

    /**
     * Determine which invitation flow screen applies for the pending invitation.
     */
    #[Computed]
    public function state(): string
    {
        $invitation = $this->invitation;

        if (! $invitation instanceof Invitation) {
            return 'invalid';
        }

        if ($invitation->role === SchoolRole::Parent) {
            return $this->resolveParentInvitationState($invitation);
        }

        if ($invitation->role->isStaff()) {
            return $this->resolveEmailInvitationState($invitation->email);
        }

        return 'invalid';
    }

    /**
     * Return the masked contact matching the invitation's verified authentication channel.
     */
    #[Computed]
    public function maskedChannelContact(): string
    {
        $invitation = $this->invitation;

        if (! $invitation instanceof Invitation) {
            return '***';
        }

        return $invitation->email !== null
            ? $invitation->maskedEmail()
            : $invitation->maskedMobile();
    }

    /**
     * Render the invitation acceptance component view.
     */
    public function render(): View
    {
        return view('livewire.invitations.accept');
    }

    /**
     * Resolve the state for a guardian-bound parent invitation or mobile-only recovery link.
     */
    private function resolveParentInvitationState(Invitation $invitation): string
    {
        if ($invitation->guardian_id === null) {
            return 'invalid';
        }

        $guardian = Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $invitation->school_id)
            ->whereKey($invitation->guardian_id)
            ->first();

        if (! $guardian instanceof Guardian) {
            return 'invalid';
        }

        $hasLinkedStudent = StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $invitation->school_id)
            ->where('guardian_id', $guardian->id)
            ->exists();

        if (! $hasLinkedStudent) {
            return 'invalid';
        }

        if ($guardian->user_id !== null) {
            if ($invitation->email !== null) {
                return 'invalid';
            }

            $linkedUser = User::query()
                ->whereKey($guardian->user_id)
                ->first();

            if (! $linkedUser instanceof User
                || $linkedUser->email !== null
                || $linkedUser->mobile === null
                || ! MobileNumber::isValid($linkedUser->mobile)) {
                return 'invalid';
            }

            if ($linkedUser->activeSchools()->where('schools.id', '!=', $invitation->school_id)->exists()) {
                return 'invalid';
            }

            return 'mobile_recovery';
        }

        if (is_string($invitation->email) && trim($invitation->email) !== '') {
            return $this->resolveEmailInvitationState($invitation->email);
        }

        if (is_string($invitation->mobile) && MobileNumber::isValid($invitation->mobile)) {
            return $this->resolveMobileInvitationState($invitation->mobile);
        }

        return 'invalid';
    }

    /**
     * Resolve the account state for an email-verified invitation.
     */
    private function resolveEmailInvitationState(?string $rawEmail): string
    {
        if (! is_string($rawEmail) || trim($rawEmail) === '') {
            return 'invalid';
        }

        $invitedEmail = Str::lower(trim($rawEmail));
        $currentUser = auth()->user();

        if ($currentUser instanceof User) {
            return Str::lower(trim((string) $currentUser->email)) === $invitedEmail
                ? 'existing_logged_in'
                : 'wrong_user';
        }

        return User::where('email', $invitedEmail)->exists()
            ? 'must_login'
            : 'create_account';
    }

    /**
     * Resolve the account state for a mobile-only parent invitation.
     */
    private function resolveMobileInvitationState(?string $rawMobile): string
    {
        $invitedMobile = MobileNumber::normalize($rawMobile);

        if ($invitedMobile === null || ! MobileNumber::isValid($invitedMobile)) {
            return 'invalid';
        }

        $currentUser = auth()->user();

        if ($currentUser instanceof User) {
            return MobileNumber::normalize($currentUser->mobile) === $invitedMobile
                ? 'existing_logged_in'
                : 'wrong_user';
        }

        return User::where('mobile', $invitedMobile)->exists()
            ? 'must_login'
            : 'create_account';
    }

    /**
     * Check whether the client's (network, slot) bucket and network backstop still allow acceptance attempts.
     */
    private function hasRemainingAttemptRateLimit(): bool
    {
        $networkKey = 'invitation-accept-net:'.ClientNetwork::fromIp(request()->ip());

        if (RateLimiter::tooManyAttempts($networkKey, 60)) {
            $seconds = RateLimiter::availableIn($networkKey);
            $this->addError('invitation', __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]));

            return false;
        }

        $slotKey = $this->attemptRateLimitSlotKey();

        if (RateLimiter::tooManyAttempts($slotKey, 10)) {
            $seconds = RateLimiter::availableIn($slotKey);
            $this->addError('invitation', __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]));

            return false;
        }

        return true;
    }

    /**
     * Consume one rate-limit token for the active (network, slot) bucket and optionally the network backstop.
     */
    private function hitAttemptRateLimit(bool $includeNetwork = true): void
    {
        if ($includeNetwork) {
            RateLimiter::hit('invitation-accept-net:'.ClientNetwork::fromIp(request()->ip()), 60);
        }

        RateLimiter::hit($this->attemptRateLimitSlotKey(), 60);
    }

    /**
     * Build the per-(network, slot) rate limiter key so shared school Wi-Fi/CGNAT users do not block each other.
     */
    private function attemptRateLimitSlotKey(): string
    {
        $slot = $this->tokenSlot !== '' ? $this->tokenSlot : 'missing';

        return 'invitation-accept:'.ClientNetwork::fromIp(request()->ip()).':'.$slot;
    }

    /**
     * Read the SHA-256 invitation token hash bound strictly to this component's locked session slot.
     */
    private function currentSessionTokenHash(): ?string
    {
        if ($this->tokenSlot === '') {
            return null;
        }

        $slots = session(ShowInvitationController::SESSION_TOKENS_KEY, []);

        if (! is_array($slots)) {
            return null;
        }

        $tokenHash = $slots[$this->tokenSlot] ?? null;

        return is_string($tokenHash) && preg_match('/^[a-f0-9]{64}\z/', $tokenHash) === 1
            ? $tokenHash
            : null;
    }

    /**
     * Remove only this tab's token slot and any matching intended URL without disturbing other open invitation tabs.
     */
    private function forgetCurrentSlot(): void
    {
        if ($this->tokenSlot !== '') {
            $slots = session(ShowInvitationController::SESSION_TOKENS_KEY, []);

            if (is_array($slots) && array_key_exists($this->tokenSlot, $slots)) {
                unset($slots[$this->tokenSlot]);

                if ($slots === []) {
                    session()->forget(ShowInvitationController::SESSION_TOKENS_KEY);
                } else {
                    session()->put(ShowInvitationController::SESSION_TOKENS_KEY, $slots);
                }
            }
        }

        $intended = session('url.intended');

        if (is_string($intended) && str_contains($intended, '/invitations/accept')) {
            if ($this->tokenSlot === '' || str_contains($intended, 'slot='.$this->tokenSlot)) {
                session()->forget('url.intended');
            }
        }
    }

    /**
     * Clear the stale invitation slot and lingering intended URL, forcing fallback to the generic invalid screen.
     */
    private function invalidateSessionInvitation(): void
    {
        $this->reset('confirm_mobile', 'password', 'password_confirmation');
        $this->forgetCurrentSlot();
        $this->expectedInvitationId = null;
        $this->invitationLoaded = false;
        $this->resolvedInvitation = null;
        unset($this->invitation, $this->state, $this->maskedChannelContact);
    }
}
