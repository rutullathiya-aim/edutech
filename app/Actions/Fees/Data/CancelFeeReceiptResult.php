<?php

namespace App\Actions\Fees\Data;

use App\Models\FeeCharge;
use App\Models\FeeReceipt;

readonly class CancelFeeReceiptResult
{
    public function __construct(
        public FeeReceipt $receipt,
        public ?FeeCharge $bounceCharge = null,
    ) {}
}
