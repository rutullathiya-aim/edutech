<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');

        $isTokenPage = $request->is('reset-password/*', 'invitations/*', 'email/verify/*');
        $response->headers->set('Referrer-Policy', $isTokenPage ? 'no-referrer' : 'strict-origin-when-cross-origin');

        // Keep token pages and printable fee receipts out of the browser's own cache, which matters on shared school computers.
        if ($isTokenPage || $request->is('*/fees/receipts/*', '*/family/receipts/*')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        if (app()->isProduction() && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
