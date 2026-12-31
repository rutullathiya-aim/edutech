<?php

namespace App\Enums;

/**
 * Optional school term an exam belongs to, used to group exams on report cards.
 */
enum ExamTerm: string
{
    case Term1 = 'term_1';
    case Term2 = 'term_2';
    case Term3 = 'term_3';

    /**
     * Get the human-readable label for this term.
     */
    public function label(): string
    {
        return match ($this) {
            self::Term1 => __('Term 1'),
            self::Term2 => __('Term 2'),
            self::Term3 => __('Term 3'),
        };
    }
}
