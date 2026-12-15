<?php

namespace App\Actions\Fees\Data;

readonly class GenerateFeeChargesResult
{
    /**
     * @param  list<array{
     *     fee_charge_id: string,
     *     enrollment_id: string,
     *     fee_head_name: string,
     *     installment_name: string|null,
     *     amount_paise: int,
     *     paid_paise: int,
     *     current_concession_paise: int,
     *     planned_amount_paise: int|null,
     *     planned_concession_paise: int|null,
     * }>  $skippedPaidCharges
     */
    public function __construct(
        public int $chargesCreated,
        public int $chargesUpdated,
        public int $chargesReinstated,
        public int $chargesCancelled,
        public int $chargesSkippedPaid,
        public int $studentsAffected,
        public int $grossAmountPaise,
        public int $concessionAmountPaise,
        public int $netAmountPaise,
        public array $skippedPaidCharges = [],
    ) {}

    /**
     * Determine whether any charges were created, updated, reinstated, or cancelled.
     */
    public function hasChanges(): bool
    {
        return ($this->chargesCreated + $this->chargesUpdated + $this->chargesReinstated + $this->chargesCancelled) > 0;
    }

    /**
     * Build a human-readable summary of synced charge counts for toast notifications.
     */
    public function summaryText(bool $includeSkippedPaid = true): string
    {
        /** @var list<string> $parts */
        $parts = [];

        foreach ([
            [$this->chargesCreated, 'created'],
            [$this->chargesUpdated, 'updated'],
            [$this->chargesReinstated, 'reinstated'],
            [$this->chargesCancelled, 'cancelled'],
        ] as [$count, $label]) {
            if ($count > 0) {
                $parts[] = "{$count} {$label}";
            }
        }

        if ($includeSkippedPaid && $this->chargesSkippedPaid > 0) {
            $parts[] = "{$this->chargesSkippedPaid} paid skipped";
        }

        return implode(', ', $parts);
    }
}
