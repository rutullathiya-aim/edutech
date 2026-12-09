<?php

namespace App\Livewire\Invitations;

use App\Actions\Staff\AcceptInvitation;
use App\Concerns\PasswordValidationRules;
use App\Exceptions\InvalidInvitationException;
use App\Models\Invitation;
use App\Models\School;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read Invitation|null $invitation
 * @property-read string $state
 */
#[Layout('layouts::auth.card')]
#[Title('Accept invitation')]
class Accept extends Component
{
    use PasswordValidationRules;

    public string $name = '';

    public string $password = '';

    public string $password_confirmation = '';

    public bool $terms = false;

    private bool $invitationLoaded = false;

    private ?Invitation $resolvedInvitation = null;

    /**
     * Prefill invitee name for new accounts or store intended redirect URL for returning users.
     */
    public function mount(): void
    {
        $invitation = $this->invitation;

        if (! $invitation instanceof Invitation) {
            session()->forget('pending_invitation_token');

            return;
        }

        if ($this->state === 'create_account') {
            $this->name = $invitation->name;
        } elseif ($this->state === 'must_login') {
            session()->put('url.intended', route('invitations.accept'));
        }
    }

    /**
     * Handle Case A: register a new user under the invitation's email and accept the invitation.
     */
    public function registerAndAccept(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->ensureWithinAttemptRateLimit('register')) {
            $this->reset('password', 'password_confirmation');

            return;
        }

        if ($this->state !== 'create_account') {
            $this->reset('password', 'password_confirmation');

            if ($this->state === 'invalid') {
                $this->invalidateSessionInvitation();

                return;
            }

            $this->addError('invitation', __('Please sign in with the invited account to accept this invitation.'));

            return;
        }

        $rawToken = session('pending_invitation_token');

        if (! is_string($rawToken) || trim($rawToken) === '') {
            $this->invalidateSessionInvitation();

            return;
        }

        $this->name = trim($this->name);

        try {
            /** @var array{name: string, password: string} $validated */
            $validated = $this->validate([
                'name' => ['bail', 'required', 'string', 'max:100'],
                'password' => $this->passwordRules(),
                'terms' => ['accepted'],
            ]);
        } catch (ValidationException $e) {
            $this->reset('password', 'password_confirmation');

            throw $e;
        }

        try {
            $result = $acceptInvitation->handle($rawToken, null, $validated);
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
        session()->forget(['pending_invitation_token', 'url.intended']);

        $this->redirectRoute('dashboard', ['school' => $result['school']->id]);
    }

    /**
     * Handle Case C: accept a pending invitation as the authenticated matching user.
     */
    public function acceptExisting(AcceptInvitation $acceptInvitation): void
    {
        if (! $this->ensureWithinAttemptRateLimit('existing')) {
            return;
        }

        $currentUser = auth()->user();

        if ($this->state !== 'existing_logged_in' || ! $currentUser instanceof User) {
            if ($this->state === 'invalid') {
                $this->invalidateSessionInvitation();

                return;
            }

            $this->addError('invitation', __('You are not signed in with the invited email address.'));

            return;
        }

        $rawToken = session('pending_invitation_token');

        if (! is_string($rawToken) || trim($rawToken) === '') {
            $this->invalidateSessionInvitation();

            return;
        }

        try {
            $result = $acceptInvitation->handle($rawToken, $currentUser);
        } catch (InvalidInvitationException) {
            $this->invalidateSessionInvitation();

            return;
        }

        session()->forget(['pending_invitation_token', 'url.intended']);

        $this->redirectRoute('dashboard', ['school' => $result['school']->id]);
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
        $rawToken = session('pending_invitation_token');

        if (! is_string($rawToken) || trim($rawToken) === '') {
            $this->resolvedInvitation = null;

            return null;
        }

        $invitation = Invitation::findPendingByToken($rawToken);

        if (! $invitation instanceof Invitation) {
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
     * Determine which of the four invitation screens (or invalid fallback) applies.
     */
    #[Computed]
    public function state(): string
    {
        $invitation = $this->invitation;

        if (! $invitation instanceof Invitation) {
            return 'invalid';
        }

        $rawEmail = $invitation->email;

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
     * Render the invitation acceptance component view.
     */
    public function render(): View
    {
        return view('livewire.invitations.accept');
    }

    /**
     * Throttle repeated invitation acceptance attempts per client IP address.
     */
    private function ensureWithinAttemptRateLimit(string $action): bool
    {
        $key = 'invitation-accept:'.$action.':'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 10)) {
            $seconds = RateLimiter::availableIn($key);
            $this->addError('invitation', __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]));

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    /**
     * Clear the stale invitation token and force the view to fall back to the generic invalid screen.
     */
    private function invalidateSessionInvitation(): void
    {
        $this->reset('password', 'password_confirmation');
        session()->forget('pending_invitation_token');
        $this->invitationLoaded = false;
        $this->resolvedInvitation = null;
        unset($this->invitation, $this->state);
    }
}
