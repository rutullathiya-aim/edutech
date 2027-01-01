<?php

namespace App\Actions\Fees\Data;

readonly class SaveFeeStructureResult
{
    public function __construct(
        public int $oldTotalPaise,
        public int $newTotalPaise,
        public int $lineCount,
        public bool $changed,
        public bool $hasUnpaidStructureCharges = false,
    ) {}
}
