<?php

namespace App\Enums;

enum GuardianRelationship: string
{
    case Father = 'father';
    case Mother = 'mother';
    case Guardian = 'guardian';
    case Grandparent = 'grandparent';
    case Sibling = 'sibling';
    case Other = 'other';

    /**
     * Get the human-readable relationship label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Father => __('Father'),
            self::Mother => __('Mother'),
            self::Guardian => __('Guardian'),
            self::Grandparent => __('Grandparent'),
            self::Sibling => __('Sibling'),
            self::Other => __('Other'),
        };
    }
}
