<?php

namespace App\Enums;

enum HolidayType: string
{
    case General = 'general';
    case Vacation = 'vacation';

    /**
     * Get the user-facing label for this holiday type.
     */
    public function label(): string
    {
        return match ($this) {
            self::General => __('General'),
            self::Vacation => __('Vacation'),
        };
    }

    /**
     * Get the Flux badge color representing this holiday type.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::General => 'sky',
            self::Vacation => 'purple',
        };
    }
}
