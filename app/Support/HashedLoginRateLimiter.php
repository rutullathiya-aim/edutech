<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

class HashedLoginRateLimiter extends LoginRateLimiter
{
    /**
     * Normalize a login identifier for consistent rate-limit bucketing.
     *
     * Valid Indian mobile numbers collapse to canonical +91XXXXXXXXXX so all formatting
     * variants share one throttle bucket; all other inputs fall back to lowercased ASCII.
     */
    public static function normalizeKeyInput(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return '';
        }

        if (! str_contains($trimmed, '@')) {
            $normalizedMobile = MobileNumber::normalize($trimmed);

            if ($normalizedMobile !== null && MobileNumber::isValid($normalizedMobile)) {
                return $normalizedMobile;
            }
        }

        return Str::transliterate(Str::lower($trimmed));
    }

    /**
     * Get the cache key Fortify counts failed logins under.
     *
     * Fortify's own key holds the plain identifier and raw IP. This one stores only
     * a hash of the normalized identifier, and groups IPv6 clients by network like the other limits.
     */
    protected function throttleKey(Request $request): string
    {
        $username = $request->input(Fortify::username());
        $normalized = self::normalizeKeyInput(is_string($username) ? $username : null);

        return 'login|'.hash('xxh128', $normalized).'|'.ClientNetwork::fromIp($request->ip());
    }
}
