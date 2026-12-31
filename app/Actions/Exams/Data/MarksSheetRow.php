<?php

namespace App\Actions\Exams\Data;

use App\Enums\ExamMarkStatus;
use App\Support\CompactDecimal;
use App\Support\ExamMarkCell;

readonly class MarksSheetRow
{
    /**
     * @param  array<string, string>  $cells  Canonical cell per paper part ULID, blank when no mark is saved
     * @param  array<string, string>  $markIds  Saved mark ULID per paper part ULID
     */
    public function __construct(
        public string $enrollmentId,
        public ?int $rollNumber,
        public string $studentName,
        public bool $hasLeft,
        public array $cells,
        public array $markIds,
        public ?string $photoPath = null,
    ) {}

    /**
     * Determine whether every part of the paper has a mark, an absence, or an exemption for this student.
     */
    public function isComplete(): bool
    {
        return ! in_array(ExamMarkCell::BLANK, $this->cells, true);
    }

    /**
     * Add up the parts entered so far for display, counting absent as zero and leaving out exempt and blank parts.
     */
    public function enteredTotal(): ?string
    {
        $total = 0.0;
        $hasCountedPart = false;

        foreach ($this->cells as $cell) {
            $status = ExamMarkCell::status($cell);

            if ($status === null || $status === ExamMarkStatus::Exempt) {
                continue;
            }

            $hasCountedPart = true;

            if ($status === ExamMarkStatus::Present) {
                $total += (float) $cell;
            }
        }

        return $hasCountedPart ? CompactDecimal::format($total) : null;
    }
}
