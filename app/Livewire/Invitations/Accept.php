<?php

namespace App\Livewire\Invitations;

use App\Actions\Invitations\AcceptInvitation;
use App\Concerns\ProfileValidationRules;
use App\Enums\InvitationAcceptState;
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
use App\Support\RetryWait;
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
 * @property-read InvitationAcceptState $state
 * @property-read string $maskedChannelContact
 */
#[Layout('layouts::auth')]
#[Title('Accept invitation')]
class Accept extends Component
{
    use ProfileValidationRules;

    private const int NETWORK_MAX_ATTEMPTS = 60;

    private const int SLOT_MAX_ATTEMPTS = 10;

    private const int ATTEMPT_DECAY_SECONDS = 60;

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

        if (! $invitation instanceof Invitation || $this->state === InvitationAcceptState::Invalid) {
            $this->forgetCurrentSlot();

            return;
        }

        $this->expectedInvitationId = $invitation->id;

        if ($this->state === InvitationAcceptState::CreateAccount) {
            $this->name = $invitation->name;
        } elseif ($this->state === InvitationAcceptState::MustLogin) {
            session()->put('url.intended', route('invitations.accept', ['slot' => $this->tokenSlot]));
        }
    }

    /**
     * Handle Case A: register a new user under the invitation's verified contact and accept the invitation.
     *
     * Cheap local fields are checked before a rate-limit token is used, so typos never lock anyone out.
     * The token is used before the action runs its password breach check, which calls an outside service.
     */
    public function registerAndAccept(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->hasRemainingAttemptRateLimit()) {
            $this->reset('password', 'password_confirmation');

            return;
        }

        if ($this->state !== InvitationAcceptState::CreateAccount) {
            $this->reset('password', 'password_confirmation');

            if ($this->state === InvitationAcceptState::Invalid) {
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

        try {
            /** @var array{name: string, password: string, terms: bool} $validated */
            $validated = $this->validate([
                'name' => $this->nameRules(),
                'password' => ['bail', 'required', 'string', 'confirmed'],
                'terms' => ['accepted'],
            ]);
        } catch (ValidationException $e) {
            $this->reset('password', 'password_confirmation');

            throw $e;
        }

        $this->hitAttemptRateLimit();

        try {
            $result = $acceptInvitation->handleByTokenHash(
                tokenHash: $tokenHash,
                newAccountInput: [
                    'name' => $validated['name'],
                    'password' => $validated['password'],
                    'terms' => (bool) $validated['terms'],
                ],
                ipAddress: request()->ip(),
                userAgent: request()->userAgent(),
            );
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
     *
     * A valid signed-in accept only counts against this tab's limit, so people sharing school Wi-Fi never block each other.
     * Accepting may sign out the account's other sessions, so this session is re-stamped to stay signed in.
     */
    public function acceptExisting(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->hasRemainingAttemptRateLimit()) {
            return;
        }

        $currentUser = auth()->user();

        if ($this->state !== InvitationAcceptState::ExistingLoggedIn || ! $currentUser instanceof User) {
            $this->hitAttemptRateLimit();

            if ($this->state === InvitationAcceptState::Invalid) {
                $this->invalidateSessionInvitation();

                return;
            }

            $this->addError('invitation', __('You are not signed in with the invited account.'));

            return;
        }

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

        session()->put(EnsureSessionVersionIsCurrent::SESSION_KEY, $result['user']->session_version);

        $this->forgetCurrentSlot();

        $this->redirectRoute('dashboard', ['school' => $result['school']->id]);
    }

    /**
     * Handle single-school mobile-only parent password recovery with full mobile confirmation.
     *
     * Like account creation, local fields are checked before a rate-limit token is used, and the token before the breach check.
     */
    public function resetPasswordWithRecovery(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->hasRemainingAttemptRateLimit()) {
            $this->reset('password', 'password_confirmation');

            return;
        }

        if ($this->state !== InvitationAcceptState::MobileRecovery) {
            $this->reset('password', 'password_confirmation');

            if ($this->state === InvitationAcceptState::Invalid) {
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
    public function state(): InvitationAcceptState
    {
        $invitation = $this->invitation;

        if (! $invitation instanceof Invitation) {
            return InvitationAcceptState::Invalid;
        }

        if ($invitation->role === SchoolRole::Parent) {
            return $this->resolveParentInvitationState($invitation);
        }

        if ($invitation->role->isStaff()) {
            return $this->resolveEmailInvitationState($invitation->email);
        }

        return InvitationAcceptState::Invalid;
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
    private function resolveParentInvitationState(Invitation $invitation): InvitationAcceptState
    {
        if ($invitation->guardian_id === null) {
            return InvitationAcceptState::Invalid;
        }

        $guardian = Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $invitation->school_id)
            ->whereKey($invitation->guardian_id)
            ->first();

        if (! $guardian instanceof Guardian) {
            return InvitationAcceptState::Invalid;
        }

        $hasLinkedStudent = StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $invitation->school_id)
            ->where('guardian_id', $guardian->id)
            ->exists();

        if (! $hasLinkedStudent) {
            return InvitationAcceptState::Invalid;
        }

        if ($guardian->user_id !== null) {
            if ($invitation->email !== null) {
                return InvitationAcceptState::Invalid;
            }

            $linkedUser = User::query()
                ->whereKey($guardian->user_id)
                ->first();

            if (! $linkedUser instanceof User
                || $linkedUser->email !== null
                || $linkedUser->mobile === null
                || ! MobileNumber::isValid($linkedUser->mobile)) {
                return InvitationAcceptState::Invalid;
            }

            if ($linkedUser->activeSchools()->where('schools.id', '!=', $invitation->school_id)->exists()) {
                return InvitationAcceptState::Invalid;
            }

            return InvitationAcceptState::MobileRecovery;
        }

        if (is_string($invitation->email) && trim($invitation->email) !== '') {
            return $this->resolveEmailInvitationState($invitation->email);
        }

        if (is_string($invitation->mobile) && MobileNumber::isValid($invitation->mobile)) {
            return $this->resolveMobileInvitationState($invitation->mobile);
        }

        return InvitationAcceptState::Invalid;
    }

    /**
     * Resolve the account state for an email-verified invitation.
     */
    private function resolveEmailInvitationState(?string $rawEmail): InvitationAcceptState
    {
        if (! is_string($rawEmail) || trim($rawEmail) === '') {
            return InvitationAcceptState::Invalid;
        }

        $invitedEmail = Str::lower(trim($rawEmail));
        $currentUser = auth()->user();

        if ($currentUser instanceof User) {
            return Str::lower(trim((string) $currentUser->email)) === $invitedEmail
                ? InvitationAcceptState::ExistingLoggedIn
                : InvitationAcceptState::WrongUser;
        }

        return User::where('email', $invitedEmail)->exists()
            ? InvitationAcceptState::MustLogin
            : InvitationAcceptState::CreateAccount;
    }

    /**
     * Resolve the account state for a mobile-only parent invitation.
     */
    private function resolveMobileInvitationState(?string $rawMobile): InvitationAcceptState
    {
        $invitedMobile = MobileNumber::normalize($rawMobile);

        if ($invitedMobile === null || ! MobileNumber::isValid($invitedMobile)) {
            return InvitationAcceptState::Invalid;
        }

        $currentUser = auth()->user();

        if ($currentUser instanceof User) {
            return MobileNumber::normalize($currentUser->mobile) === $invitedMobile
                ? InvitationAcceptState::ExistingLoggedIn
                : InvitationAcceptState::WrongUser;
        }

        return User::where('mobile', $invitedMobile)->exists()
            ? InvitationAcceptState::MustLogin
            : InvitationAcceptState::CreateAccount;
    }

    /**
     * Check whether the client's (network, slot) bucket and network backstop still allow acceptance attempts.
     */
    private function hasRemainingAttemptRateLimit(): bool
    {
        $networkKey = 'invitation-accept-net:'.ClientNetwork::fromIp(request()->ip());

        if (RateLimiter::tooManyAttempts($networkKey, self::NETWORK_MAX_ATTEMPTS)) {
            $this->addThrottleError($networkKey);

            return false;
        }

        $slotKey = $this->attemptRateLimitSlotKey();

        if (RateLimiter::tooManyAttempts($slotKey, self::SLOT_MAX_ATTEMPTS)) {
            $this->addThrottleError($slotKey);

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
            RateLimiter::hit('invitation-accept-net:'.ClientNetwork::fromIp(request()->ip()), self::ATTEMPT_DECAY_SECONDS);
        }

        RateLimiter::hit($this->attemptRateLimitSlotKey(), self::ATTEMPT_DECAY_SECONDS);
    }

    /**
     * Show the "try again in :wait" error for the given limiter key, worded the same way as school registration.
     */
    private function addThrottleError(string $key): void
    {
        $this->addError('invitation', __('Too many attempts. Please try again in :wait.', ['wait' => RetryWait::describe(RateLimiter::availableIn($key))]));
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
