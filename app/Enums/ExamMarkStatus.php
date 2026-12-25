<?php

namespace App\Enums;

/**
 * Whether a student sat a paper part: present with marks, absent (counts as zero), or exempt (left out of totals).
 */
enum ExamMarkStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Exempt = 'exempt';

    /**
     * Get the human-readable label for this mark status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Present => __('Present'),
            self::Absent => __('Absent'),
            self::Exempt => __('Exempt'),
        };
    }

    /**
     * Get the short code shown in mark grids and results in place of a number.
     */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Present => __('P'),
            self::Absent => __('AB'),
            self::Exempt => __('EX'),
        };
    }
}
