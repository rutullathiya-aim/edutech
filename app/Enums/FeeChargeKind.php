<?php

namespace App\Enums;

enum FeeChargeKind: string
{
    case Structure = 'structure';
    case LateFee = 'late_fee';
    case Manual = 'manual';
    case OpeningBalance = 'opening_balance';

    /**
     * Get the human-readable fee charge origin label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Structure => __('Fee structure'),
            self::LateFee => __('Late fee'),
            self::Manual => __('Manual charge'),
            self::OpeningBalance => __('Opening balance'),
        };
    }
}
