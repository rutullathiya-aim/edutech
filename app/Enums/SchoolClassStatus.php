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

    /**
     * Get the Flux badge color representing this class status.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Active => 'green',
            self::Inactive => 'zinc',
        };
    }
}
