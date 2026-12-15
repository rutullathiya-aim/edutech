<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

class HashedLoginRateLimiter extends LoginRateLimiter
{
    /**
     * Get the cache key Fortify counts failed logins under.
     *
     * Fortify's own key holds the plain email address and raw IP. This one stores only
     * a hash of the email, and groups IPv6 clients by network like the other limits.
     */
    protected function throttleKey(Request $request): string
    {
        $username = $request->input(Fortify::username());
        $username = is_string($username) ? $username : '';

        return 'login|'.hash('xxh128', Str::transliterate(Str::lower($username))).'|'.ClientNetwork::fromIp($request->ip());
    }
}
