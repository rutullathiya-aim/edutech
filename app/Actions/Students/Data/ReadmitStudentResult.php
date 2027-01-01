<?php

namespace App\Actions\Students\Data;

use App\Actions\Fees\Data\EnrollmentFeeSync;
use App\Models\Enrollment;

/**
 * The result of re-admitting a former student: the enrollment that is active again, and how its fees were synced.
 */
readonly class ReadmitStudentResult
{
    public function __construct(
        public Enrollment $enrollment,
        public bool $reinstated,
        public EnrollmentFeeSync $feeSync,
    ) {}
}
