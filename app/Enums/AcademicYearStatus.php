<?php

namespace App\Enums;

enum AcademicYearStatus: string
{
    case Open = 'open';
    case Current = 'current';
    case Closed = 'closed';

    /**
     * Get the user-facing label for this academic year status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Open => __('Open'),
            self::Current => __('Current'),
            self::Closed => __('Closed'),
        };
    }
}
