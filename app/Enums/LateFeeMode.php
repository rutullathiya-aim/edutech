<?php

namespace App\Enums;

/**
 * How an instalment's late fee grows once the grace period is over.
 */
enum LateFeeMode: string
{
    case Flat = 'flat';
    case PerDay = 'per_day';
    case PerMonth = 'per_month';

    /**
     * Get the human-readable label for this late fee mode.
     */
    public function label(): string
    {
        return match ($this) {
            self::Flat => __('Fixed amount, once'),
            self::PerDay => __('Per day late'),
            self::PerMonth => __('Per month or part month late'),
        };
    }
}
