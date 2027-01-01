<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched once after transaction commit when a fee receipt is recorded.
 */
class FeePaymentReceived
{
    use Dispatchable;

    /**
     * Create a new event instance carrying only non-sensitive identifiers for downstream notifications.
     */
    public function __construct(
        public readonly string $schoolId,
        public readonly string $feeReceiptId,
        public readonly string $enrollmentId,
    ) {}
}
