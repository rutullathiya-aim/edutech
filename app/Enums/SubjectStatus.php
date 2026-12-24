<?php

namespace App\Enums;

enum SubjectStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    /**
     * Get the user-facing label for this subject status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Inactive => __('Inactive'),
        };
    }

    /**
     * Get the Flux badge color representing this subject status.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Active => 'green',
            self::Inactive => 'zinc',
        };
    }
}
