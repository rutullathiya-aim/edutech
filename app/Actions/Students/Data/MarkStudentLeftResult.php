<?php

namespace App\Actions\Students\Data;

use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Models\Enrollment;

readonly class MarkStudentLeftResult
{
    public function __construct(
        public Enrollment $enrollment,
        public bool $feeSynced,
        public ?GenerateFeeChargesResult $feeSyncResult = null,
        public bool $feeSyncSkipped = false,
        public ?string $feeSyncError = null,
    ) {}
}
