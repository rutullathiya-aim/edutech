<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * A non-secret "this browser recently signed in" hint shared with the marketing domain.
 *
 * The session cookie stays host-only on the app domain, so the marketing site cannot see
 * who is signed in. This marker lives on the parent domain and only lets the marketing home
 * page forward returning users to the app; the app still authenticates every request, so a
 * stale or forged marker merely leads to the login page.
 */
class SignedInMarker
{
    public const string COOKIE = 'signed_in';

    /**
     * Marker lifetime for users who ticked "Remember me".
     */
    public const int REMEMBERED_LIFETIME_MINUTES = 60 * 24 * 30;

    /**
     * The parent domain shared by the app and marketing hosts (e.g. ".edutech.com"),
     * or null when the app domain is not a subdomain of the marketing domain.
     */
    public static function cookieDomain(): ?string
    {
        $marketingDomain = config('app.marketing_domain');
        $appDomain = config('app.app_domain');

        if (! is_string($marketingDomain) || $marketingDomain === '' || ! is_string($appDomain)) {
            return null;
        }

        if (! str_ends_with($appDomain, '.'.$marketingDomain)) {
            return null;
        }

        return '.'.$marketingDomain;
    }

    /**
     * Build the marker cookie set after a successful login.
     */
    public static function make(bool $remember, bool $secure): ?Cookie
    {
        $domain = self::cookieDomain();

        if ($domain === null) {
            return null;
        }

        $lifetimeMinutes = $remember
            ? self::REMEMBERED_LIFETIME_MINUTES
            : (int) config('session.lifetime');

        return cookie(
            name: self::COOKIE,
            value: '1',
            minutes: $lifetimeMinutes,
            path: '/',
            domain: $domain,
            secure: $secure,
            httpOnly: true,
            sameSite: 'lax',
        );
    }

    /**
     * Build the cookie that removes the marker on logout.
     */
    public static function forget(): ?Cookie
    {
        $domain = self::cookieDomain();

        if ($domain === null) {
            return null;
        }

        return cookie()->forget(self::COOKIE, '/', $domain);
    }

    /**
     * Determine whether the request carries a valid marker.
     */
    public static function isPresent(Request $request): bool
    {
        return $request->cookie(self::COOKIE) === '1';
    }
}
