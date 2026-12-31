<?php

namespace App\Actions\Exams\Data;

use App\Enums\ExamResultStatus;

/**
 * One student's results in one exam: each paper, and the total, percentage, grade, and result once every mark is in.
 */
readonly class StudentResult
{
    /**
     * @param  array<string, PaperResult>  $papers  Result per paper ULID
     * @param  string|null  $totalObtained  Marks obtained across the graded papers, without trailing zeros
     * @param  int|null  $totalMaxMarks  Maximum marks across the graded papers
     * @param  string|null  $percent  Overall percentage without trailing zeros
     * @param  string|null  $grade  Grade the overall percentage earns
     * @param  ExamResultStatus|null  $status  Null when there is nothing to grade: no papers, or exempt from every paper
     */
    public function __construct(
        public string $enrollmentId,
        public ?int $rollNumber,
        public string $studentName,
        public bool $hasLeft,
        public array $papers,
        public ?string $totalObtained,
        public ?int $totalMaxMarks,
        public ?string $percent,
        public ?string $grade,
        public ?ExamResultStatus $status,
        public ?string $photoPath = null,
    ) {}
}
