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
            self::All => __('All students'),
            self::NewAdmissions => __('New admissions only'),
        };
    }
}
