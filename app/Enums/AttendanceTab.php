<?php

namespace App\Enums;

enum AttendanceTab: string
{
    case DailyAttendance = 'daily-attendance';
    case MonthlyAttendance = 'monthly-attendance';

    /**
     * Get the default tab shown when no valid tab is specified.
     */
    public static function default(): self
    {
        return self::DailyAttendance;
    }

    /**
     * Resolve a tab key from client input, falling back to the default tab for anything invalid.
     */
    public static function resolve(mixed $tab): self
    {
        if (! is_string($tab)) {
            return self::default();
        }

        return self::tryFrom(strtolower(trim($tab))) ?? self::default();
    }

    /**
     * Get the user-facing navigation label for this attendance tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::DailyAttendance => __('Daily attendance'),
            self::MonthlyAttendance => __('Monthly attendance'),
        };
    }

    /**
     * Get the icon name for this attendance tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::DailyAttendance => 'clipboard-document-check',
            self::MonthlyAttendance => 'table-cells',
        };
    }
}
