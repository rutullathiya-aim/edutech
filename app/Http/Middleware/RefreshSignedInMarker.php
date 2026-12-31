<?php

namespace App\Http\Middleware;

use App\Support\SignedInMarker;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Re-issue the signed-in marker on every authenticated app-domain response.
 *
 * The session is an idle timeout that keeps extending while the user is active,
 * so the marker must be refreshed alongside it; this also covers sessions that
 * started before the marker existed.
 */
class RefreshSignedInMarker
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            $request->getHost() !== config('app.app_domain')
            || ! Auth::check()
            || Cookie::hasQueued(SignedInMarker::COOKIE)
        ) {
            return $response;
        }

        $isRemembered = $request->cookies->has(Auth::guard()->getRecallerName());

        $marker = SignedInMarker::make($isRemembered, $request->isSecure());

        if ($marker !== null) {
            Cookie::queue($marker);
        }

        return $response;
    }
}
