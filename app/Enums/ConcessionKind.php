<?php

namespace App\Enums;

enum ConcessionKind: string
{
    case Percent = 'percent';
    case FixedPaise = 'fixed_paise';

    /**
     * Get the human-readable concession calculation mode label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Percent => 'Percentage',
            self::FixedPaise => 'Fixed amount',
        };
    }
}
