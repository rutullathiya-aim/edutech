<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

class IndianDate
{
    public const string TIMEZONE = 'Asia/Kolkata';

    /**
     * Get the current calendar date ("today") in India Standard Time.
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    /**
     * Strictly parse an Indian dd/mm/yyyy date string into a CarbonImmutable instance.
     */
    public static function parseStrict(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $trimmed) !== 1) {
            return null;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!d/m/Y', $trimmed);
        } catch (Throwable) {
            return null;
        }

        if (! $parsed instanceof CarbonImmutable || $parsed->format('d/m/Y') !== $trimmed) {
            return null;
        }

        return $parsed;
    }

    /**
     * Parse a dd/mm/yyyy UI date string and return Y-m-d for database validation and storage.
     */
    public static function toDatabaseDate(?string $value): ?string
    {
        return static::parseStrict($value)?->toDateString();
    }

    /**
     * Strictly parse a YYYY-MM-DD database date string into a CarbonImmutable instance.
     */
    public static function parseDatabaseDate(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            return null;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed);
        } catch (Throwable) {
            return null;
        }

        if (! $parsed instanceof CarbonImmutable || $parsed->toDateString() !== $trimmed) {
            return null;
        }

        return $parsed;
    }

    /**
     * Format a date instance or YYYY-MM-DD date string as dd/mm/yyyy for UI display.
     */
    public static function format(CarbonInterface|string|null $date): string
    {
        if (is_string($date)) {
            $trimmed = trim($date);

            if ($trimmed === '') {
                return '';
            }

            $parsed = static::parseDatabaseDate($trimmed);

            if ($parsed instanceof CarbonImmutable) {
                return $parsed->format('d/m/Y');
            }

            try {
                return CarbonImmutable::parse($trimmed)->format('d/m/Y');
            } catch (Throwable) {
                return '';
            }
        }

        return $date?->format('d/m/Y') ?? '';
    }

    /**
     * Format a timestamp in India Standard Time for UI display.
     */
    public static function formatDateTime(?CarbonInterface $dateTime): string
    {
        return $dateTime?->timezone(self::TIMEZONE)->format('d M Y, h:i A') ?? '';
    }
}
