<?php

namespace App\Enums;

/**
 * Register states the daily attendance list can be filtered by.
 */
enum AttendanceRegisterFilter: string
{
    case NotMarked = 'not_marked';
    case Marked = 'marked';
    case NoStudents = 'no_students';

    /**
     * Get the user-facing filter label.
     */
    public function label(): string
    {
        return match ($this) {
            self::NotMarked => __('Not marked'),
            self::Marked => __('Marked'),
            self::NoStudents => __('No students'),
        };
    }

    /**
     * Resolve client input to a filter, or null for "all registers".
     */
    public static function resolve(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(trim($value)) : null;
    }
}
