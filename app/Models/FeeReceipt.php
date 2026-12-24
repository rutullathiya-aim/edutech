<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\PaymentMode;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\FeeReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Append-only payment receipt numbered sequentially inside the academic year paid_on falls in.
 *
 * Financial columns cannot be modified or deleted once created; receipts may only be cancelled or reprint-tracked.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $enrollment_id
 * @property int $receipt_number
 * @property string $receipt_number_formatted
 * @property string $idempotency_key
 * @property CarbonImmutable $paid_on
 * @property int $amount_paise
 * @property PaymentMode $payment_mode
 * @property string|null $reference
 * @property string|null $bank_name
 * @property CarbonImmutable|null $cheque_date
 * @property string|null $remarks
 * @property string $collected_by
 * @property int $print_count
 * @property CarbonImmutable|null $first_printed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 * @property-read Enrollment $enrollment
 * @property-read User $collectedBy
 * @property-read User|null $cancelledBy
 */
#[Fillable([
    'academic_year_id',
    'enrollment_id',
    'receipt_number',
    'receipt_number_formatted',
    'idempotency_key',
    'paid_on',
    'amount_paise',
    'payment_mode',
    'reference',
    'bank_name',
    'cheque_date',
    'remarks',
    'collected_by',
])]
class FeeReceipt extends Model
{
    /** @use HasFactory<FeeReceiptFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'print_count' => 0,
    ];

    /**
     * Protect financial receipt columns from mutation and forbid physical deletes.
     */
    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Fee receipts cannot be deleted; cancel the receipt instead.');
        });

        static::saving(static function (FeeReceipt $receipt): void {
            if (! $receipt->exists) {
                return;
            }

            $allowedMutable = [
                'cancelled_at',
                'cancelled_by',
                'cancel_reason',
                'print_count',
                'first_printed_at',
                'updated_at',
            ];

            $disallowedDirty = array_diff(array_keys($receipt->getDirty()), $allowedMutable);

            if ($disallowedDirty !== []) {
                throw new LogicException('Existing fee receipt details cannot be modified; cancel the receipt instead.');
            }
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
            'receipt_number' => 'integer',
            'paid_on' => DateOnly::class,
            'amount_paise' => 'integer',
            'payment_mode' => PaymentMode::class,
            'cheque_date' => DateOnly::class,
            'print_count' => 'integer',
            'first_printed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Scope query to active (non-cancelled) fee receipts.
     *
     * @param  Builder<FeeReceipt>  $query
     * @return Builder<FeeReceipt>
     */
    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /**
     * Determine whether this receipt has been cancelled.
     */
    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * Get the academic year this receipt is numbered under (determined by paid_on).
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the student enrollment whose fee charges this receipt pays.
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Get the individual fee charge allocations paid by this receipt.
     *
     * @return HasMany<FeeReceiptAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(FeeReceiptAllocation::class);
    }

    /**
     * Get the staff user who recorded this receipt.
     *
     * @return BelongsTo<User, $this>
     */
    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    /**
     * Get the staff user who cancelled this receipt, if cancelled.
     *
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
