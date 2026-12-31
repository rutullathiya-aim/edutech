<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class EnsureContactIsVerified
{
    /**
     * Specify the redirect route for the middleware.
     */
    public static function redirectTo(string $route): string
    {
        return static::class.':'.$route;
    }

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $redirectToRoute = null): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $request->expectsJson()
                ? abort(403, __('Your contact information is not verified.'))
                : Redirect::guest(URL::route($redirectToRoute ?: 'login'));
        }

        if ($user->hasVerifiedContact()) {
            return $next($request);
        }

        if ($user->email !== null) {
            return $request->expectsJson()
                ? abort(403, __('Your email address is not verified.'))
                : Redirect::guest(URL::route($redirectToRoute ?: 'verification.notice'));
        }

        return $request->expectsJson()
            ? abort(403, __('Your contact information is not verified.'))
            : Redirect::guest(URL::route($redirectToRoute ?: 'contact.verification.notice'));
    }
}
