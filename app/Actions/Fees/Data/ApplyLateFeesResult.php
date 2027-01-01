<?php

namespace App\Actions\Fees\Data;

readonly class ApplyLateFeesResult
{
    public function __construct(
        public int $chargesCreated,
        public int $studentsAffected,
        public int $totalAmountPaise,
        public int $skippedExistingCount,
        public int $chargesUpdated = 0,
    ) {}

    /**
     * Determine whether applying would create or raise any late fee.
     */
    public function hasChanges(): bool
    {
        return $this->chargesCreated > 0 || $this->chargesUpdated > 0;
    }
}
