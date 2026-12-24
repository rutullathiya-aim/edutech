<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign out sessions opened before the user's session_version last changed, on every session driver.
 *
 * Each session records the version it was signed in under, stamped by the request that signs it in.
 * Bumping users.session_version (invitation acceptance does this when it verifies an account) signs
 * out every other session on its next request; the request that bumps it re-stamps its own session.
 */
class EnsureSessionVersionIsCurrent
{
    /**
     * Session key holding the session_version this session was signed in under.
     */
    public const string SESSION_KEY = 'auth_session_version';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     *
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $user = $request->user();

        if (
            $user instanceof User
            && $session->has(self::SESSION_KEY)
            && $session->get(self::SESSION_KEY) !== $user->session_version
        ) {
            Auth::logoutCurrentDevice();
            $session->flush();

            throw new AuthenticationException('Unauthenticated.', [Auth::getDefaultDriver()]);
        }

        $response = $next($request);

        // Stamp sessions that signed in during this request (or predate this check) with the current version.
        $user = $request->user();

        if ($user instanceof User && ! $session->has(self::SESSION_KEY)) {
            $session->put(self::SESSION_KEY, $user->session_version);
        }

        return $response;
    }
}
