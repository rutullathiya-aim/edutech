<?php

namespace App\Enums;

enum FeeHeadAppliesTo: string
{
    case All = 'all';
    case NewAdmissions = 'new_admissions';

    /**
     * Get the human-readable applicability label.
     */
    public function label(): string
    {
        return match ($this) {
            self::All => 'All students',
            self::NewAdmissions => 'New admissions only',
        };
    }
}
