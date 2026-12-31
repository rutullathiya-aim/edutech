<?php

namespace App\Enums;

enum AcademicYearStatus: string
{
    case Open = 'open';
    case Current = 'current';
    case Closed = 'closed';

    /**
     * Build select options for the academic year status filter.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            self::cases(),
        );
    }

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

    /**
     * Get the Flux badge color representing this academic year status.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Open => 'sky',
            self::Current => 'green',
            self::Closed => 'zinc',
        };
    }
}
