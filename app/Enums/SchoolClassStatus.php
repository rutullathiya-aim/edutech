<?php

namespace App\Enums;

enum SchoolClassStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    /**
     * Get the user-facing label for this class status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Inactive => __('Inactive'),
        };
    }
}
