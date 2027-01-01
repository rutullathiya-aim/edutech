<?php

namespace App\Enums;

enum SubjectKind: string
{
    case Scholastic = 'scholastic';
    case CoScholastic = 'co_scholastic';

    /**
     * Build select options for the subjects category filter.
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
     * Get the human-readable label for the subject kind.
     */
    public function label(): string
    {
        return match ($this) {
            self::Scholastic => __('Scholastic'),
            self::CoScholastic => __('Co-Scholastic'),
        };
    }

    /**
     * Get the Flux badge color representing this subject kind.
     */
    public function badgeColor(): string
    {
        return match ($this) {
            self::Scholastic => 'sky',
            self::CoScholastic => 'purple',
        };
    }
}
