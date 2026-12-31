<?php

namespace App\Actions\Students\Data;

use App\Models\Student;

/**
 * The result of saving a student's profile: whether anything changed and whether a name or date-of-birth correction was recorded.
 */
readonly class UpdateStudentResult
{
    public function __construct(
        public Student $student,
        public bool $changed,
        public bool $identityCorrected = false,
    ) {}
}
