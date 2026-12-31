<?php

namespace App\Livewire\Settings;

use App\Concerns\PasswordValidationRules;
use App\Livewire\Actions\Logout;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class DeleteUserForm extends Component
{
    use PasswordValidationRules;

    public string $password = '';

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
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        if ($user->hasAnyMembership()) {
            abort(403, 'Users with school memberships cannot delete their accounts.');
        }

        $rateLimitKey = 'delete-account:'.$user->id;

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);

            throw ValidationException::withMessages([
                'password' => __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]),
            ]);
        }

        try {
            $this->validate([
                'password' => $this->currentPasswordRules(),
            ]);
        } catch (ValidationException $e) {
            RateLimiter::hit($rateLimitKey, 60);
            $this->reset('password');

            throw $e;
        }

        RateLimiter::clear($rateLimitKey);

        tap($user, $logout(...))->delete();

        $this->redirect('/', navigate: true);
    }

    /**
     * Render the delete user form view.
     */
    public function render(): View
    {
        return view('livewire.settings.delete-user-form');
    }
}
