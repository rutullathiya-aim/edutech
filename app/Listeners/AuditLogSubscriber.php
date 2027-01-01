<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\EmailMasker;
use App\Support\MobileMasker;
use App\Support\MobileNumber;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

class AuditLogSubscriber
{
    /**
     * Handle user login.
     */
    public function handleUserLogin(Login $event): void
    {
        if ($event->user instanceof Model) {
            activity('auth')
                ->causedBy($event->user)
                ->performedOn($event->user)
                ->event('login')
                ->log('User logged in');
        }
    }

    /**
     * Handle failed login.
     */
    public function handleFailedLogin(Failed $event): void
    {
        $rawIdentifier = $event->credentials['email'] ?? $event->credentials['username'] ?? null;
        $user = $event->user;
        $trimmedIdentifier = is_string($rawIdentifier) ? trim($rawIdentifier) : null;
        $isEmail = $trimmedIdentifier !== null && filter_var($trimmedIdentifier, FILTER_VALIDATE_EMAIL) !== false;
        $normalizedMobile = $trimmedIdentifier !== null && ! $isEmail && ! str_contains($trimmedIdentifier, '@')
            ? MobileNumber::normalize($trimmedIdentifier)
            : null;
        $isValidMobile = $normalizedMobile !== null && MobileNumber::isValid($normalizedMobile);

        if (! $user) {
            if ($isEmail) {
                $user = User::where('email', Str::lower($trimmedIdentifier))->first();
            } elseif ($isValidMobile) {
                $user = User::where('mobile', $normalizedMobile)->first();
            }
        }

        $activity = activity('auth')->event('failed_login');

        if ($user instanceof Model) {
            $activity->performedOn($user);
        } elseif ($isEmail) {
            $activity->withProperty('attempted_email', $this->maskEmail($trimmedIdentifier));
        } elseif ($isValidMobile) {
            $activity->withProperty('attempted_mobile', $this->maskMobile($normalizedMobile));
        }

        $activity->log('Failed login attempt');
    }

    /**
     * Mask an email address to protect privacy.
     */
    protected function maskEmail(string $email): string
    {
        return EmailMasker::mask($email);
    }

    /**
     * Mask a mobile number to protect privacy.
     */
    protected function maskMobile(?string $mobile): string
    {
        return MobileMasker::mask($mobile);
    }

    /**
     * Handle user logout.
     */
    public function handleUserLogout(Logout $event): void
    {
        if ($event->user instanceof Model) {
            activity('auth')
                ->causedBy($event->user)
                ->performedOn($event->user)
                ->event('logout')
                ->log('User logged out');
        }
    }

    /**
     * Handle password reset.
     */
    public function handlePasswordReset(PasswordReset $event): void
    {
        if ($event->user instanceof Model) {
            activity('auth')
                ->causedBy($event->user)
                ->performedOn($event->user)
                ->event('password_reset')
                ->log('Password reset successfully');
        }
    }

    /**
     * Handle 2FA enabled.
     */
    public function handleTwoFactorEnabled(TwoFactorAuthenticationConfirmed $event): void
    {
        activity('auth')
            ->causedBy($event->user)
            ->performedOn($event->user)
            ->event('two_factor_enabled')
            ->log('Two-factor authentication enabled');
    }

    /**
     * Handle 2FA disabled.
     */
    public function handleTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        activity('auth')
            ->causedBy($event->user)
            ->performedOn($event->user)
            ->event('two_factor_disabled')
            ->log('Two-factor authentication disabled');
    }

    /**
     * Handle passkey registered.
     */
    public function handlePasskeyRegistered(PasskeyRegistered $event): void
    {
        if ($event->user instanceof Model) {
            activity('auth')
                ->causedBy($event->user)
                ->performedOn($event->user)
                ->event('passkey_added')
                ->withProperty('name', $event->passkey->name ?? null)
                ->log('Passkey added');
        }
    }

    /**
     * Handle passkey deleted.
     */
    public function handlePasskeyDeleted(PasskeyDeleted $event): void
    {
        if ($event->user instanceof Model) {
            activity('auth')
                ->causedBy($event->user)
                ->performedOn($event->user)
                ->event('passkey_removed')
                ->withProperty('name', $event->passkey->name ?? null)
                ->log('Passkey removed');
        }
    }

    /**
     * Register the listeners for the subscriber.
     *
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'handleUserLogin',
            Failed::class => 'handleFailedLogin',
            Logout::class => 'handleUserLogout',
            PasswordReset::class => 'handlePasswordReset',
            TwoFactorAuthenticationConfirmed::class => 'handleTwoFactorEnabled',
            TwoFactorAuthenticationDisabled::class => 'handleTwoFactorDisabled',
            PasskeyRegistered::class => 'handlePasskeyRegistered',
            PasskeyDeleted::class => 'handlePasskeyDeleted',
        ];
    }
}
