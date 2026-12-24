<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\PasswordResetLinkResponse;
use App\Models\User;
use App\Support\ClientNetwork;
use App\Support\HashedLoginRateLimiter;
use App\Support\MobileNumber;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use Livewire\Livewire;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            SuccessfulPasswordResetLinkRequestResponse::class,
            PasswordResetLinkResponse::class,
        );

        $this->app->singleton(
            FailedPasswordResetLinkRequestResponse::class,
            PasswordResetLinkResponse::class,
        );

        $this->app->bind(LoginRateLimiter::class, HashedLoginRateLimiter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureAuthentication();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configurePasswordConfirmation();
    }

    /**
     * Require a recent password confirmation for Livewire requests from pages that require one.
     */
    private function configurePasswordConfirmation(): void
    {
        Livewire::addPersistentMiddleware([
            RequirePassword::class,
        ]);
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify user lookup and credential verification.
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $rawIdentifier = $request->input(Fortify::username());
            $password = $request->input('password');

            if (! is_string($rawIdentifier) || ! is_string($password) || $password === '') {
                return null;
            }

            $trimmed = trim($rawIdentifier);

            if ($trimmed === '') {
                return null;
            }

            if (str_contains($trimmed, '@')) {
                $user = User::query()
                    ->where('email', Str::lower($trimmed))
                    ->first();
            } else {
                $normalizedMobile = MobileNumber::normalize($trimmed);

                if ($normalizedMobile === null || ! MobileNumber::isValid($normalizedMobile)) {
                    return null;
                }

                $user = User::query()
                    ->where('mobile', $normalizedMobile)
                    ->first();
            }

            if (! $user instanceof User || ! is_string($user->password) || $user->password === '') {
                return null;
            }

            return Hash::check($password, $user->password) ? $user : null;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (): View => view('livewire.auth.login'));
        Fortify::verifyEmailView(fn (): View => view('livewire.auth.verify-email'));
        Fortify::twoFactorChallengeView(fn (): View => view('livewire.auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn (): View => view('livewire.auth.confirm-password'));
        Fortify::registerView(fn (): View => view('livewire.auth.register'));
        Fortify::resetPasswordView(fn (): View => view('livewire.auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn (): View => view('livewire.auth.forgot-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request): Limit {
            $loginId = $request->session()->get('login.id');
            $throttleKey = is_scalar($loginId) && (string) $loginId !== ''
                ? (string) $loginId
                : ClientNetwork::fromIp($request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $username = $request->input(Fortify::username());
            $normalized = HashedLoginRateLimiter::normalizeKeyInput(is_string($username) ? $username : null);

            $throttleKey = $normalized.'|'.ClientNetwork::fromIp($request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request): Limit {
            $credentialId = $request->input('credential.id');
            $credentialId = is_string($credentialId) && $credentialId !== '' ? $credentialId : $request->session()->getId();

            return Limit::perMinute(10)->by($credentialId.'|'.ClientNetwork::fromIp($request->ip()));
        });

        RateLimiter::for('password-reset', function (Request $request): array {
            $network = ClientNetwork::fromIp($request->ip());

            return [
                Limit::perMinute(5)->by('minute|'.$network),
                Limit::perHour(20)->by('hour|'.$network),
            ];
        });
    }
}
