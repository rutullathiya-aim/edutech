<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\PaymentMode;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\FeeRefundFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Append-only refund voucher: money the school paid back against charges a student had paid, such as a caution deposit
 * returned at TC time or fees returned after a withdrawal. Numbered inside the academic year refunded_on falls in.
 *
 * Financial columns cannot be modified or deleted once created; a refund recorded by mistake is cancelled instead.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $enrollment_id
 * @property int $refund_number
 * @property string $refund_number_formatted
 * @property string $idempotency_key
 * @property CarbonImmutable $refunded_on
 * @property int $amount_paise
 * @property PaymentMode $payment_mode
 * @property string|null $reference
 * @property string $reason
 * @property string $refunded_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 * @property-read Enrollment $enrollment
 * @property-read User $refundedBy
 * @property-read User|null $cancelledBy
 */
#[Fillable([
    'academic_year_id',
    'enrollment_id',
    'refund_number',
    'refund_number_formatted',
    'idempotency_key',
    'refunded_on',
    'amount_paise',
    'payment_mode',
    'reference',
    'reason',
    'refunded_by',
])]
class FeeRefund extends Model
{
    /** @use HasFactory<FeeRefundFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * Protect financial refund columns from mutation and forbid physical deletes.
     */
    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Fee refunds cannot be deleted; cancel the refund instead.');
        });

        static::saving(static function (FeeRefund $refund): void {
            if (! $refund->exists) {
                return;
            }

            $disallowedDirty = array_diff(array_keys($refund->getDirty()), [
                'cancelled_at',
                'cancelled_by',
                'cancel_reason',
                'updated_at',
            ]);

            if ($disallowedDirty !== []) {
                throw new LogicException('Existing fee refund details cannot be modified; cancel the refund instead.');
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
            'refund_number' => 'integer',
            'refunded_on' => DateOnly::class,
            'amount_paise' => 'integer',
            'payment_mode' => PaymentMode::class,
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Scope query to refunds that were not cancelled.
     *
     * @param  Builder<FeeRefund>  $query
     * @return Builder<FeeRefund>
     */
    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /**
     * Determine whether this refund has been cancelled.
     */
    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /**
     * Get the academic year this refund is numbered under (determined by refunded_on).
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the student enrollment whose paid charges this refund pays back.
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Get the per-charge lines of this refund.
     *
     * @return HasMany<FeeRefundLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeRefundLine::class);
    }

    /**
     * Get the staff user who recorded this refund.
     *
     * @return BelongsTo<User, $this>
     */
    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    /**
     * Get the staff user who cancelled this refund, if cancelled.
     *
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
