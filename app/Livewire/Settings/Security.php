<?php

namespace App\Livewire\Settings;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Exception;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\DeletePasskey;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * @property-read array{title: string, description: string, buttonText: string} $modalConfig
 */
#[Title('Security settings')]
class Security extends Component
{
    use PasswordValidationRules;

    #[Locked]
    public bool $canManageTwoFactor = false;

    #[Locked]
    public bool $twoFactorEnabled = false;

    #[Locked]
    public bool $requiresConfirmation = false;

    #[Locked]
    public string $qrCodeSvg = '';

    #[Locked]
    public string $manualSetupKey = '';

    #[Locked]
    public bool $canManagePasskeys = false;

    /**
     * @var array<int, array{id: int, name: string, authenticator: string|null, created_at_diff: string, last_used_at_diff: string|null}>
     */
    #[Locked]
    public array $passkeys = [];

    #[Locked]
    public ?int $deletingPasskeyId = null;

    #[Locked]
    public string $deletingPasskeyName = '';

    public string $current_password = '';

    public string $password = '';

    public string $password_confirmation = '';

    #[Validate('required|string|size:6', onUpdate: false)]
    public string $code = '';

    public bool $showModal = false;

    public bool $showVerificationStep = false;

    public bool $showDeleteModal = false;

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
    public function mount(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        $user = $this->authenticatedUser();
        $this->canManageTwoFactor = Features::canManageTwoFactorAuthentication();

        if ($this->canManageTwoFactor) {
            if (Fortify::confirmsTwoFactorAuthentication() && $user->two_factor_confirmed_at === null) {
                $disableTwoFactorAuthentication($user);
            }

            $this->twoFactorEnabled = $user->hasEnabledTwoFactorAuthentication();
            $this->requiresConfirmation = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        $this->canManagePasskeys = Features::canManagePasskeys();

        if ($this->canManagePasskeys) {
            $this->loadPasskeys();
        }
    }

    /**
     * Update the password for the currently authenticated user.
     */
    public function updatePassword(): void
    {
        $user = $this->authenticatedUser();
        $rateLimitKey = 'update-password:'.$user->id;

        if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw ValidationException::withMessages([
                'current_password' => __('Too many password attempts. Please try again in :seconds seconds.', [
                    'seconds' => RateLimiter::availableIn($rateLimitKey),
                ]),
            ]);
        }

        try {
            /** @var array{current_password: string, password: string} $validated */
            $validated = $this->validate([
                'current_password' => $this->currentPasswordRules(),
                'password' => $this->passwordRules(),
            ]);
        } catch (ValidationException $e) {
            RateLimiter::hit($rateLimitKey, 60);
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        RateLimiter::clear($rateLimitKey);

        $user->update([
            'password' => $validated['password'],
        ]);

        Auth::logoutOtherDevices($validated['password']);

        activity('auth')
            ->causedBy($user)
            ->performedOn($user)
            ->event('password_changed')
            ->log('Password updated');

        $this->reset('current_password', 'password', 'password_confirmation');

        Flux::toast(variant: 'success', text: __('Password updated.'));
    }

    /**
     * Load the user's passkeys.
     */
    public function loadPasskeys(): void
    {
        if (! $this->canManagePasskeys) {
            abort(403);
        }

        $this->passkeys = $this->authenticatedUser()->passkeys()
            ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
            ->latest()
            ->get()
            ->map(fn ($passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at_diff' => $passkey->created_at->diffForHumans(),
                'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
            ])
            ->all();
    }

    /**
     * Show the delete confirmation modal.
     */
    public function confirmDelete(mixed $passkeyId): void
    {
        if (! $this->canManagePasskeys) {
            abort(403);
        }

        $normalizedId = $this->normalizePasskeyId($passkeyId);
        $passkey = $this->authenticatedUser()->passkeys()->findOrFail($normalizedId);

        $this->deletingPasskeyId = $passkey->id;
        $this->deletingPasskeyName = $passkey->name;
        $this->showDeleteModal = true;
    }

    /**
     * Delete the passkey.
     */
    public function deletePasskey(DeletePasskey $deletePasskey): void
    {
        if (! $this->canManagePasskeys) {
            abort(403);
        }

        if ($this->deletingPasskeyId === null) {
            return;
        }

        $user = $this->authenticatedUser();
        $passkey = $user->passkeys()->findOrFail($this->deletingPasskeyId);

        $deletePasskey($user, $passkey);

        $this->closeDeleteModal();
        $this->loadPasskeys();
    }

    /**
     * Close the delete confirmation modal.
     */
    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->deletingPasskeyId = null;
        $this->deletingPasskeyName = '';
    }

    /**
     * Enable two-factor authentication for the user.
     */
    public function enable(EnableTwoFactorAuthentication $enableTwoFactorAuthentication): void
    {
        if (! $this->canManageTwoFactor) {
            abort(403);
        }

        $user = $this->authenticatedUser();

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $this->twoFactorEnabled = true;

            return;
        }

        $enableTwoFactorAuthentication($user);

        if (! $this->requiresConfirmation) {
            $this->twoFactorEnabled = $user->hasEnabledTwoFactorAuthentication();
        }

        $this->loadSetupData($user);

        $this->showModal = true;
    }

    /**
     * Show the two-factor verification step if necessary.
     */
    public function showVerificationIfNecessary(): void
    {
        if (! $this->canManageTwoFactor) {
            abort(403);
        }

        if ($this->requiresConfirmation) {
            $this->showVerificationStep = true;

            $this->resetErrorBag();

            return;
        }

        $this->closeModal();
    }

    /**
     * Confirm two-factor authentication for the user.
     */
    public function confirmTwoFactor(ConfirmTwoFactorAuthentication $confirmTwoFactorAuthentication): void
    {
        if (! $this->canManageTwoFactor) {
            abort(403);
        }

        $user = $this->authenticatedUser();
        $rateLimitKey = 'confirm-two-factor:'.$user->id;

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            throw ValidationException::withMessages([
                'code' => __('Too many attempts. Please try again in :seconds seconds.', [
                    'seconds' => RateLimiter::availableIn($rateLimitKey),
                ]),
            ]);
        }

        $this->validate();

        try {
            $confirmTwoFactorAuthentication($user, $this->code);
        } catch (ValidationException $e) {
            RateLimiter::hit($rateLimitKey, 60);

            throw ValidationException::withMessages([
                'code' => $e->errors()['code'] ?? [__('The provided two factor authentication code was invalid.')],
            ]);
        }

        RateLimiter::clear($rateLimitKey);

        $this->closeModal();

        $this->twoFactorEnabled = true;
    }

    /**
     * Reset two-factor verification state.
     */
    public function resetVerification(): void
    {
        $this->reset('code', 'showVerificationStep');

        $this->resetErrorBag();
    }

    /**
     * Disable two-factor authentication for the user.
     */
    public function disable(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        if (! $this->canManageTwoFactor) {
            abort(403);
        }

        $user = $this->authenticatedUser();
        $disableTwoFactorAuthentication($user);

        $this->twoFactorEnabled = false;
    }

    /**
     * Close the two-factor authentication modal.
     */
    public function closeModal(): void
    {
        $this->reset(
            'code',
            'manualSetupKey',
            'qrCodeSvg',
            'showModal',
            'showVerificationStep',
        );

        $this->resetErrorBag();

        if ($this->canManageTwoFactor && ! $this->requiresConfirmation) {
            $this->twoFactorEnabled = $this->authenticatedUser()->hasEnabledTwoFactorAuthentication();
        }
    }

    /**
     * Get the current modal configuration state.
     *
     * @return array{title: string, description: string, buttonText: string}
     */
    #[Computed]
    public function modalConfig(): array
    {
        if ($this->twoFactorEnabled) {
            return [
                'title' => __('Two-factor authentication enabled'),
                'description' => __('Two-factor authentication is now enabled. Scan the QR code or enter the setup key in your authenticator app.'),
                'buttonText' => __('Close'),
            ];
        }

        if ($this->showVerificationStep) {
            return [
                'title' => __('Verify authentication code'),
                'description' => __('Enter the 6-digit code from your authenticator app.'),
                'buttonText' => __('Continue'),
            ];
        }

        return [
            'title' => __('Enable two-factor authentication'),
            'description' => __('To finish enabling two-factor authentication, scan the QR code or enter the setup key in your authenticator app.'),
            'buttonText' => __('Continue'),
        ];
    }

    /**
     * Render the security settings view.
     */
    public function render(): View
    {
        return view('livewire.settings.security');
    }

    /**
     * Load the two-factor authentication setup data for the user.
     */
    private function loadSetupData(User $user): void
    {
        $encryptedSecret = $user->two_factor_secret;

        if (! is_string($encryptedSecret) || $encryptedSecret === '') {
            $this->addError('setupData', __('Failed to fetch setup data.'));
            $this->reset('qrCodeSvg', 'manualSetupKey');

            return;
        }

        try {
            $decrypted = decrypt($encryptedSecret);

            if (! is_string($decrypted) || $decrypted === '') {
                throw new Exception('Invalid two-factor secret.');
            }

            $this->qrCodeSvg = $user->twoFactorQrCodeSvg();
            $this->manualSetupKey = $decrypted;
        } catch (Exception) {
            $this->addError('setupData', __('Failed to fetch setup data.'));

            $this->reset('qrCodeSvg', 'manualSetupKey');
        }
    }

    /**
     * Normalize an untrusted passkey identifier before querying user passkeys.
     */
    private function normalizePasskeyId(mixed $passkeyId): int
    {
        if (is_int($passkeyId)) {
            return $passkeyId;
        }

        if (is_string($passkeyId) && ctype_digit($passkeyId)) {
            return (int) $passkeyId;
        }

        abort(404);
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
