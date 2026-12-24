<?php

namespace App\Support;

class MobileMasker
{
    /**
     * Mask a mobile number for safe logging and UI display, exposing only trailing digits.
     */
    public static function mask(?string $mobile): string
    {
        if ($mobile === null || trim($mobile) === '') {
            return '***';
        }

        $trimmed = trim($mobile);
        $normalized = MobileNumber::normalize($trimmed);

        if ($normalized !== null && preg_match('/^\+91([6-9]\d{9})$/', $normalized, $matches) === 1) {
            $digits = $matches[1];
        } else {
            $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        }

        $length = strlen($digits);

        if ($length <= 4) {
            return '***';
        }

        if ($length <= 6) {
            return str_repeat('*', $length - 2).substr($digits, -2);
        }

        return str_repeat('*', $length - 4).substr($digits, -4);
    }
}
