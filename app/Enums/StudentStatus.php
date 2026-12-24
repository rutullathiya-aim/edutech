<?php

namespace App\Enums;

enum StudentStatus: string
{
    case Active = 'active';
    case Left = 'left';
    case PassedOut = 'passed_out';

    /**
     * Get the human-readable label for this student status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Left => __('Left'),
            self::PassedOut => __('Passed out'),
        };
    }

    /**
     * Get the Flux badge color representing this student status.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Active => 'green',
            self::PassedOut => 'sky',
            self::Left => 'zinc',
        };
    }
}
