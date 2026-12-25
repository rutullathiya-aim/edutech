<?php

namespace App\Actions\Exams\Data;

use App\Support\CompactDecimal;
use App\Support\ExamMarkCell;

/**
 * One student's result in one paper: the parts as saved and, once every part is filled in, the marks and grade.
 */
readonly class PaperResult
{
    /**
     * @param  array<string, string>  $cells  Canonical cell per paper part ULID, blank when no mark is saved
     * @param  bool  $isComplete  Every part has marks, an absence, or an exemption
     * @param  bool  $isExempt  The student is exempt from every part, so the paper is left out of the total
     * @param  bool  $isAbsent  The student was absent from every part they were not exempt from
     * @param  int  $obtainedHundredths  Marks obtained in hundredths, zero until the paper is graded
     * @param  int  $maxMarks  Maximum marks of the parts the student was not exempt from, zero until the paper is graded
     * @param  string|null  $percent  Percentage of the maximum, without trailing zeros, once graded
     * @param  string|null  $grade  Grade the percentage earns on the class's scale, once graded
     * @param  bool  $isBelowPassMarks  The marks are below the paper's pass marks
     */
    public function __construct(
        public array $cells,
        public bool $isComplete,
        public bool $isExempt,
        public bool $isAbsent,
        public int $obtainedHundredths,
        public int $maxMarks,
        public ?string $percent,
        public ?string $grade,
        public bool $isBelowPassMarks,
    ) {}

    /**
     * Determine whether the paper counts toward the total: every part is filled in and the student wrote at least one.
     */
    public function isGraded(): bool
    {
        return $this->isComplete && ! $this->isExempt;
    }

    /**
     * Get the marks obtained without trailing zeros, or null until the paper is graded.
     */
    public function obtained(): ?string
    {
        return $this->isGraded() ? CompactDecimal::format($this->obtainedHundredths / 100) : null;
    }

    /**
     * Get the paper as results show it: the marks, AB when absent from every part written, EX when exempt from
     * every part, or blank while marks are missing.
     */
    public function display(): string
    {
        if (! $this->isComplete) {
            return ExamMarkCell::BLANK;
        }

        if ($this->isExempt) {
            return ExamMarkCell::EXEMPT;
        }

        if ($this->isAbsent) {
            return ExamMarkCell::ABSENT;
        }

        return CompactDecimal::format($this->obtainedHundredths / 100);
    }
}
