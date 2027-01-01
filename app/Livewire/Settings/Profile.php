<?php

namespace App\Livewire\Settings;

use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Support\MobileNumber;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * @property-read bool $hasUnverifiedEmail
 * @property-read bool $showDeleteUser
 * @property-read User $currentUser
 */
#[Title('Profile settings')]
class Profile extends Component
{
    use ProfileValidationRules, WithFileUploads;

    public string $name = '';

    public ?string $email = null;

    public ?string $mobile = null;

    public mixed $photo = null;

    public ?string $gender = null;

    public ?string $date_of_birth = null;

    public ?string $blood_group = null;

    public ?string $address_line = null;

    public ?string $city = null;

    public ?string $state = null;

    public ?string $pincode = null;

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
        $this->email = $user->email;
        $this->mobile = $user->mobile;
        $this->gender = $user->gender?->value;
        $this->date_of_birth = $user->date_of_birth?->format('Y-m-d');
        $this->blood_group = $user->blood_group?->value;
        $this->address_line = $user->address_line;
        $this->city = $user->city;
        $this->state = $user->state?->value;
        $this->pincode = $user->pincode;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = $this->authenticatedUser();
        $originalEmail = $user->email;

        $this->email = is_string($this->email) ? $this->normalizeNullable($this->email) : null;

        if ($this->email !== null && config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        if ($originalEmail === null) {
            $this->mobile = $user->mobile;
        } else {
            $this->mobile = filled($this->mobile) ? MobileNumber::normalize($this->mobile) : null;
        }

        $this->gender = $this->normalizeNullable($this->gender);
        $this->date_of_birth = $this->normalizeNullable($this->date_of_birth);
        $this->blood_group = $this->normalizeNullable($this->blood_group);
        $this->address_line = $this->normalizeNullable($this->address_line);
        $this->city = $this->normalizeNullable($this->city);
        $this->state = $this->normalizeNullable($this->state);
        $this->pincode = $this->normalizeNullable($this->pincode);

        $validated = $this->validate($this->profileRules(
            userId: $user->id,
            emailRequired: ! ($originalEmail === null && $user->mobile_verified_at !== null),
        ));

        $user->fill(Arr::except($validated, ['photo']));

        if ($user->isDirty('email') || $user->isDirty('mobile')) {
            $confirmedAt = now()->unix() - (int) session('auth.password_confirmed_at', 0);
            $timeout = (int) config('auth.password_timeout', 900);

            if ($confirmedAt > $timeout) {
                session()->put('url.intended', route('profile.edit'));
                $this->redirectRoute('password.confirm');

                return;
            }
        }

        $shouldSendEmailVerification = $user->isDirty('email') && $user->email !== null;

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        if ($user->isDirty('mobile')) {
            $user->mobile_verified_at = null;
        }

        if ($this->photo instanceof TemporaryUploadedFile) {
            $previousAvatarPath = $user->avatar_path;
            $storedPath = $this->photo->store('avatars/'.$user->id, 'public');

            if (is_string($storedPath)) {
                $user->avatar_path = $storedPath;

                if (is_string($previousAvatarPath) && $previousAvatarPath !== '' && $previousAvatarPath !== $storedPath) {
                    Storage::disk('public')->delete($previousAvatarPath);
                }
            }

            $this->photo = null;
        }

        $user->save();

        if ($shouldSendEmailVerification) {
            $user->sendEmailVerificationNotification();
        }

        if ($originalEmail !== null && $user->email !== $originalEmail && $user->email !== null) {
            Notification::route('mail', $originalEmail)->notify(
                new EmailChangedNotification($originalEmail, $user->email)
            );
        }

        unset($this->hasUnverifiedEmail, $this->showDeleteUser, $this->currentUser);
        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /**
     * Remove the user's saved profile photo.
     */
    public function removeAvatar(): void
    {
        $user = $this->authenticatedUser();

        if (is_string($user->avatar_path) && $user->avatar_path !== '') {
            Storage::disk('public')->delete($user->avatar_path);
            $user->avatar_path = null;
            $user->save();
        }

        $this->photo = null;
        unset($this->currentUser);
        Flux::toast(variant: 'success', text: __('Profile photo removed.'));
    }

    /**
     * Expose the current authenticated user to the profile view.
     */
    #[Computed]
    public function currentUser(): User
    {
        return $this->authenticatedUser();
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = $this->authenticatedUser();

        if ($user->email === null) {
            return;
        }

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

        return $user instanceof User
            && filled($user->email)
            && ! $user->hasVerifiedEmail();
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

    /**
     * Normalize optional string input to null when blank.
     */
    private function normalizeNullable(?string $value): ?string
    {
        $trimmed = $value !== null ? trim($value) : '';

        return $trimmed !== '' ? $trimmed : null;
    }
}
