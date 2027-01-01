<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Builds the audit properties that prove someone accepted the Terms of Service and Privacy Policy.
 */
final class TermsConsent
{
    /**
     * Get the terms version, acceptance time, and the IP and browser the terms were accepted from.
     *
     * @return array{terms_version: string, terms_accepted_at: string, terms_accepted_ip: string|null, terms_accepted_user_agent: string|null}
     */
    public static function properties(CarbonInterface $acceptedAt, ?string $ipAddress, ?string $userAgent): array
    {
        return [
            'terms_version' => (string) config('schools.terms_version', '2026-11-01'),
            'terms_accepted_at' => $acceptedAt->toIso8601String(),
            'terms_accepted_ip' => $ipAddress,
            'terms_accepted_user_agent' => $userAgent === null ? null : Str::limit($userAgent, 500, ''),
        ];
    }
}
