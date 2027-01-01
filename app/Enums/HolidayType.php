<?php

namespace App\Enums;

enum HolidayType: string
{
    case General = 'general';
    case Vacation = 'vacation';

    /**
     * Build select options for the holidays type filter.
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
