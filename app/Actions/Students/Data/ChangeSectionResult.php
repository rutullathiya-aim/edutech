<?php

namespace App\Actions\Students\Data;

use App\Actions\Fees\Data\EnrollmentFeeSync;
use App\Models\Enrollment;

/**
 * The result of moving an enrollment to another section, and of re-billing its fees when the class changed.
 */
readonly class ChangeSectionResult
{
    public function __construct(
        public Enrollment $enrollment,
        public bool $classChanged = false,
        public ?EnrollmentFeeSync $feeSync = null,
    ) {}
}
