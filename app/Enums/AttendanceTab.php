<?php

namespace App\Enums;

enum AttendanceTab: string
{
    case Daily = 'daily';
    case Absentees = 'absentees';
    case Register = 'register';
    case Reports = 'reports';

    /**
     * Get the default tab shown when no valid tab is specified.
     */
    public static function default(): self
    {
        return self::Daily;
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
            self::Daily => __('Daily'),
            self::Absentees => __('Absentees'),
            self::Register => __('Monthly register'),
            self::Reports => __('Reports'),
        };
    }

    /**
     * Get the icon name for this attendance tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Daily => 'clipboard-document-check',
            self::Absentees => 'user-x',
            self::Register => 'table-cells',
            self::Reports => 'chart-bar',
        };
    }
}
