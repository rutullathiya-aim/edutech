<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\SignedInMarker;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Cookie;

class SignedInMarkerSubscriber
{
    /**
     * Set the signed-in marker after any successful login (password, passkey, 2FA, or remember-me).
     */
    public function handleLogin(Login $event): void
    {
        if ($event->user instanceof User) {
            $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
        }

        $marker = SignedInMarker::make($event->remember, request()->isSecure());

        if ($marker !== null) {
            Cookie::queue($marker);
        }
    }

    /**
     * Remove the signed-in marker on logout.
     */
    public function handleLogout(Logout $event): void
    {
        $marker = SignedInMarker::forget();

        if ($marker !== null) {
            Cookie::queue($marker);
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
            Login::class => 'handleLogin',
            Logout::class => 'handleLogout',
        ];
    }
}
