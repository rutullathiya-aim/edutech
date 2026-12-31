<?php

namespace App\Enums;

/**
 * Register states the daily attendance list can be filtered by.
 */
enum AttendanceRegisterFilter: string
{
    case NotMarked = 'not_marked';
    case Marked = 'marked';

    /**
     * Build select options for the daily attendance register filter.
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
     * Get the user-facing filter label.
     */
    public function label(): string
    {
        return match ($this) {
            self::NotMarked => __('Not marked'),
            self::Marked => __('Marked'),
        };
    }

    /**
     * Resolve client input to a filter, or null for "all registers".
     */
    public static function resolve(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(trim($value)) : null;
    }
}
