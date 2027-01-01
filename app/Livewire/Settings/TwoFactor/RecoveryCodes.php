<?php

namespace App\Livewire\Settings\TwoFactor;

use App\Models\User;
use Exception;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Features;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RecoveryCodes extends Component
{
    /** @var list<string> */
    #[Locked]
    public array $recoveryCodes = [];

    /**
     * Ensure an authenticated user exists and two-factor authentication is enabled on every request.
     */
    public function boot(): void
    {
        if (! Auth::user() instanceof User || ! Features::canManageTwoFactorAuthentication()) {
            abort(403);
        }
    }

    /**
     * Load the recovery codes so the user can view them.
     */
    public function viewRecoveryCodes(): void
    {
        $this->loadRecoveryCodes();
    }

    /**
     * Generate new recovery codes for the user.
     */
    public function regenerateRecoveryCodes(GenerateNewRecoveryCodes $generateNewRecoveryCodes): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        $rateLimitKey = 'regenerate-recovery-codes:'.$user->id;

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            $this->addError('recoveryCodes', __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]));

            return;
        }

        RateLimiter::hit($rateLimitKey, 60);
        $generateNewRecoveryCodes($user);

        $this->loadRecoveryCodes();
    }

    /**
     * Render the recovery codes view.
     */
    public function render(): View
    {
        return view('livewire.settings.two-factor.recovery-codes');
    }

    /**
     * Load the recovery codes for the user.
     */
    private function loadRecoveryCodes(): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        $encryptedCodes = $user->two_factor_recovery_codes;

        if ($user->hasEnabledTwoFactorAuthentication() && is_string($encryptedCodes) && $encryptedCodes !== '') {
            try {
                $decrypted = decrypt($encryptedCodes);
                $decoded = is_string($decrypted) ? json_decode($decrypted, true) : null;

                $this->recoveryCodes = is_array($decoded)
                    ? array_values(array_filter($decoded, is_string(...)))
                    : [];
            } catch (Exception) {
                $this->addError('recoveryCodes', __('Failed to load recovery codes.'));

                $this->recoveryCodes = [];
            }
        }
    }
}
