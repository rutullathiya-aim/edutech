<?php

namespace App\Actions\Fees\Data;

readonly class SaveOpeningBalancesResult
{
    public function __construct(
        public int $added,
        public int $changed,
        public int $cleared,
    ) {}

    /**
     * Determine whether the save changed any opening balance.
     */
    public function hasChanges(): bool
    {
        return $this->added + $this->changed + $this->cleared > 0;
    }
}
