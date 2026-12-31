<?php

namespace App\Actions\Exams\Data;

use App\Enums\ExamResultStatus;
use App\Models\ExamClass;
use App\Models\ExamPaper;
use Illuminate\Support\Collection;

/**
 * One section's results in one exam: the papers its class writes and each student's results.
 */
readonly class SectionResults
{
    /**
     * @param  ExamClass  $examClass  With its grade scale and bands loaded
     * @param  Collection<int, ExamPaper>  $papers  In subject name order, with subjects and parts loaded
     * @param  Collection<int, StudentResult>  $students  In roll number order
     */
    public function __construct(
        public ExamClass $examClass,
        public Collection $papers,
        public Collection $students,
    ) {}

    /**
     * Count the students with the given result.
     */
    public function countWithStatus(ExamResultStatus $status): int
    {
        return $this->students->filter(static fn (StudentResult $student): bool => $student->status === $status)->count();
    }
}
