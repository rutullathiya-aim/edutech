<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\FeeChargeKind;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\FeeChargeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Individual student fee obligation snapshotted from the structure, late fee, or manual charge entry.
 *
 * Owed balance is computed dynamically (amount_paise - concession_paise - paid_paise) rather than stored as a status column.
 * A refund pays money back without reopening the charge: refunded_paise counts it and can never exceed paid_paise.
 * Closed-year restrictions are enforced in Actions rather than model hooks.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $enrollment_id
 * @property string $fee_head_id
 * @property string|null $fee_installment_id
 * @property FeeChargeKind $kind
 * @property int $amount_paise
 * @property int $concession_paise
 * @property int $paid_paise
 * @property int $refunded_paise
 * @property CarbonImmutable $due_date
 * @property string|null $description
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 * @property-read Enrollment $enrollment
 * @property-read FeeHead $feeHead
 * @property-read FeeInstallment|null $installment
 * @property-read User $createdBy
 * @property-read User|null $cancelledBy
 */
#[Fillable([
    'academic_year_id',
    'enrollment_id',
    'fee_head_id',
    'fee_installment_id',
    'kind',
    'amount_paise',
    'concession_paise',
    'paid_paise',
    'due_date',
    'description',
    'created_by',
])]
class FeeCharge extends Model
{
    /** @use HasFactory<FeeChargeFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'concession_paise' => 0,
        'paid_paise' => 0,
        'refunded_paise' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => FeeChargeKind::class,
            'amount_paise' => 'integer',
            'concession_paise' => 'integer',
            'paid_paise' => 'integer',
            'refunded_paise' => 'integer',
            'due_date' => DateOnly::class,
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Scope query to non-cancelled fee charges.
     *
     * @param  Builder<FeeCharge>  $query
     * @return Builder<FeeCharge>
     */
    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /**
     * Determine whether this charge has been cancelled.
     */
    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * Get net payable amount in paise after concession (0 when cancelled).
     */
    public function netAmountPaise(): int
    {
        if ($this->isCancelled()) {
            return 0;
        }

        return max(0, $this->amount_paise - $this->concession_paise);
    }

    /**
     * Compute current balance owing in paise (amount - concession - paid, or 0 when cancelled).
     */
    public function owedPaise(): int
    {
        if ($this->isCancelled()) {
            return 0;
        }

        return max(0, $this->amount_paise - $this->concession_paise - $this->paid_paise);
    }

    /**
     * Get how much of the paid amount can still be refunded, in paise.
     */
    public function refundablePaise(): int
    {
        return max(0, $this->paid_paise - $this->refunded_paise);
    }

    /**
     * Get the academic year this charge belongs to.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the enrollment this charge belongs to.
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Get the fee head for this charge.
     *
     * @return BelongsTo<FeeHead, $this>
     */
    public function feeHead(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class);
    }

    /**
     * Get the billing instalment when this is a structure or late-fee charge.
     *
     * @return BelongsTo<FeeInstallment, $this>
     */
    public function installment(): BelongsTo
    {
        return $this->belongsTo(FeeInstallment::class, 'fee_installment_id');
    }

    /**
     * Get the user who generated or created this charge.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the user who cancelled this charge, if cancelled.
     *
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Get all refund lines that paid part of this charge back.
     *
     * @return HasMany<FeeRefundLine, $this>
     */
    public function refundLines(): HasMany
    {
        return $this->hasMany(FeeRefundLine::class);
    }

    /**
     * Get all fee receipt allocation lines applied against this charge.
     *
     * @return HasMany<FeeReceiptAllocation, $this>
     */
    public function receiptAllocations(): HasMany
    {
        return $this->hasMany(FeeReceiptAllocation::class);
    }
}
