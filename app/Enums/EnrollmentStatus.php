<?php

namespace App\Enums;

enum EnrollmentStatus: string
{
    case Active = 'active';
    case Promoted = 'promoted';
    case Detained = 'detained';
    case Left = 'left';

    /**
     * Get the human-readable label for this enrollment status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Promoted => __('Promoted'),
            self::Detained => __('Detained'),
            self::Left => __('Left'),
        };
    }

    /**
     * Get the Flux badge color representing this enrollment status.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Active => 'green',
            self::Promoted => 'sky',
            self::Detained => 'amber',
            self::Left => 'zinc',
        };
    }
}
