<?php

namespace App\Enums;

/**
 * A student's overall result in one exam: passed every subject, failed at least one, or still missing marks.
 */
enum ExamResultStatus: string
{
    case Pass = 'pass';
    case Fail = 'fail';
    case Incomplete = 'incomplete';

    /**
     * Get the human-readable label for this result.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pass => __('Pass'),
            self::Fail => __('Fail'),
            self::Incomplete => __('Incomplete'),
        };
    }

    /**
     * Get the Flux badge colour for this result.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Pass => 'emerald',
            self::Fail => 'rose',
            self::Incomplete => 'amber',
        };
    }
}
