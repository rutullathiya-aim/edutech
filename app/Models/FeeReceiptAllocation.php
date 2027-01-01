<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\FeeReceiptAllocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable line linking a FeeReceipt payment amount to a specific FeeCharge.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_receipt_id
 * @property string $fee_charge_id
 * @property int $amount_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read FeeReceipt $receipt
 * @property-read FeeCharge $feeCharge
 */
#[Fillable([
    'fee_receipt_id',
    'fee_charge_id',
    'amount_paise',
])]
class FeeReceiptAllocation extends Model
{
    /** @use HasFactory<FeeReceiptAllocationFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * Refuse updates and physical deletes on persisted receipt allocation lines.
     */
    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Fee receipt allocations are immutable and cannot be edited.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Fee receipt allocations cannot be deleted.');
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
        ];
    }

    /**
     * Get the parent fee receipt.
     *
     * @return BelongsTo<FeeReceipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(FeeReceipt::class, 'fee_receipt_id');
    }

    /**
     * Get the fee charge paid by this allocation.
     *
     * @return BelongsTo<FeeCharge, $this>
     */
    public function feeCharge(): BelongsTo
    {
        return $this->belongsTo(FeeCharge::class, 'fee_charge_id');
    }
}
