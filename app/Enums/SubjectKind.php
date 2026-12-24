<?php

namespace App\Enums;

enum SubjectKind: string
{
    case Scholastic = 'scholastic';
    case CoScholastic = 'co_scholastic';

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
