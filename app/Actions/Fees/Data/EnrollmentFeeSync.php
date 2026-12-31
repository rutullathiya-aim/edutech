<?php

namespace App\Actions\Fees\Data;

use App\Enums\FeeSyncOutcome;

/**
 * The result of bringing one enrollment's fee charges up to date after a student change.
 */
readonly class EnrollmentFeeSync
{
    public function __construct(
        public FeeSyncOutcome $outcome,
        public ?GenerateFeeChargesResult $result = null,
    ) {}

    /**
     * Determine whether the charges were brought up to date.
     */
    public function synced(): bool
    {
        return $this->outcome === FeeSyncOutcome::Synced;
    }
}
