<?php

namespace App\Actions\Fees\Data;

readonly class ApplyLateFeesResult
{
    public function __construct(
        public int $chargesCreated,
        public int $studentsAffected,
        public int $totalAmountPaise,
        public int $skippedExistingCount,
    ) {}
}
