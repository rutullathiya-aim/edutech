<?php

namespace App\Actions\Fees\Data;

readonly class GenerateFeeChargesResult
{
    public function __construct(
        public int $chargesCreated,
        public int $studentsAffected,
        public int $grossAmountPaise,
        public int $concessionAmountPaise,
        public int $netAmountPaise,
    ) {}
}
