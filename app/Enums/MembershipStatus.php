<?php

namespace App\Enums;

enum MembershipStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';

    /**
     * Get the user-facing label for this membership status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Disabled => __('Disabled'),
        };
    }
}
