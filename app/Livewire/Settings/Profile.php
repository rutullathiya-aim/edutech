<?php

namespace App\Livewire\Settings;

use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Support\MobileNumber;
use Flux\Flux;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read bool $hasUnverifiedEmail
 * @property-read bool $showDeleteUser
 */
#[Title('Profile settings')]
class Profile extends Component
{
    use ProfileValidationRules;

    public string $name = '';

    public string $email = '';

    public ?string $mobile = null;

    /**
     * Ensure an authenticated user exists on every Livewire request.
     */
    public function boot(): void
    {
        if (! Auth::user() instanceof User) {
            abort(403);
        }
    }

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $user = $this->authenticatedUser();

        $this->name = $user->name;
        $this->email = $user->email ?? '';
        $this->mobile = $user->mobile;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = $this->authenticatedUser();

        if (config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        if ($this->mobile !== null && trim($this->mobile) !== '') {
            $this->mobile = MobileNumber::normalize($this->mobile);
        } else {
            $this->mobile = null;
        }

        $originalEmail = $user->email;

        $validated = $this->validate($this->profileRules($user->id));

        $user->fill($validated);

        if ($user->isDirty('email') || $user->isDirty('mobile')) {
            $confirmedAt = now()->unix() - (int) session('auth.password_confirmed_at', 0);
            $timeout = (int) config('auth.password_timeout', 900);

            if ($confirmedAt > $timeout) {
                session()->put('url.intended', route('profile.edit'));
                $this->redirectRoute('password.confirm');

                return;
            }
        }

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        if ($user->isDirty('mobile')) {
            $user->mobile_verified_at = null;
        }

        $user->save();

        if ($originalEmail !== null && $user->email !== $originalEmail && $user->email !== null) {
            Notification::route('mail', $originalEmail)->notify(
                new EmailChangedNotification($originalEmail, $user->email)
            );
        }

        unset($this->hasUnverifiedEmail, $this->showDeleteUser);
        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = $this->authenticatedUser();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('schools.index', absolute: false));

            return;
        }

        $rateLimitKey = 'resend-verification:'.$user->id;

        if (RateLimiter::tooManyAttempts($rateLimitKey, 6)) {
            Flux::toast(
                variant: 'danger',
                text: __('Please wait before requesting another verification email.'),
            );

            return;
        }

        RateLimiter::hit($rateLimitKey, 60);
        $user->sendEmailVerificationNotification();

        Flux::toast(text: __('A new verification link has been sent to your email address.'));
    }

    /**
     * Determine whether the authenticated user still needs to verify their email address.
     */
    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        $user = Auth::user();

        return $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail();
    }

    /**
     * Determine whether the account deletion form should be shown.
     */
    #[Computed]
    public function showDeleteUser(): bool
    {
        $user = Auth::user();

        if (! $user instanceof User || $user->hasAnyMembership()) {
            return false;
        }

        return $user->hasVerifiedEmail();
    }

    /**
     * Render the profile settings view.
     */
    public function render(): View
    {
        return view('livewire.settings.profile');
    }

    /**
     * Resolve the currently authenticated user or fail with 403.
     */
    private function authenticatedUser(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }
}
