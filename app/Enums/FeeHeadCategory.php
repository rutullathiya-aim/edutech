<?php

namespace App\Enums;

/**
 * What kind of fee a head is, used where the kind matters: the tuition fee certificate counts
 * Tuition heads, and late fees added at the counter use the Late fee head.
 */
enum FeeHeadCategory: string
{
    case Tuition = 'tuition';
    case Admission = 'admission';
    case Annual = 'annual';
    case Transport = 'transport';
    case Examination = 'examination';
    case LateFee = 'late_fee';
    case Deposit = 'deposit';
    case Other = 'other';

    /**
     * Get the human-readable label for this fee head category.
     */
    public function label(): string
    {
        return match ($this) {
            self::Tuition => __('Tuition fee'),
            self::Admission => __('Admission or registration'),
            self::Annual => __('Annual or development charges'),
            self::Transport => __('Transport'),
            self::Examination => __('Examination'),
            self::LateFee => __('Late fee'),
            self::Deposit => __('Security deposit (caution money)'),
            self::Other => __('Other'),
        };
    }
}
