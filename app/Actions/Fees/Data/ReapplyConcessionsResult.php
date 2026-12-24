<?php

namespace App\Actions\Fees\Data;

readonly class ReapplyConcessionsResult
{
    /**
     * @param  list<array{
     *     fee_charge_id: string,
     *     fee_head_name: string,
     *     installment_name: string|null,
     *     amount_paise: int,
     *     paid_paise: int,
     *     current_concession_paise: int,
     *     computed_concession_paise: int,
     * }>  $skippedPaidCharges
     */
    public function __construct(
        public int $chargesUpdated,
        public int $chargesSkippedPaid,
        public int $oldConcessionTotalPaise,
        public int $newConcessionTotalPaise,
        public array $skippedPaidCharges = [],
    ) {}
}
