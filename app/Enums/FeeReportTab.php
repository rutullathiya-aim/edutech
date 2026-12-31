<?php

namespace App\Enums;

enum FeeReportTab: string
{
    case DayBook = 'day-book';
    case Defaulters = 'defaulters';
    case ClassSummary = 'class-summary';
    case HeadWise = 'head-wise';

    /**
     * Get the default tab shown when no valid tab is specified.
     */
    public static function default(): self
    {
        return self::DayBook;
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
     * Get the user-facing navigation label for this fee report tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::DayBook => __('Day book'),
            self::Defaulters => __('Defaulters'),
            self::ClassSummary => __('Class-wise summary'),
            self::HeadWise => __('Head-wise collection'),
        };
    }

    /**
     * Get the Heroicon name for this fee report tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::DayBook => 'book-open',
            self::Defaulters => 'exclamation-triangle',
            self::ClassSummary => 'academic-cap',
            self::HeadWise => 'tag',
        };
    }
}
