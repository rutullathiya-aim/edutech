<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\LateFeeMode;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\FeeInstallmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Academic-year billing instalment defining due date, late-fee grace window, and billing period.
 *
 * Closed-year validation belongs explicitly inside setup actions rather than model saving hooks.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $name
 * @property CarbonImmutable $due_date
 * @property int $grace_days
 * @property int $late_fee_paise
 * @property LateFeeMode $late_fee_mode
 * @property int|null $late_fee_cap_paise
 * @property int $sort_order
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 */
#[Fillable([
    'academic_year_id',
    'name',
    'due_date',
    'grace_days',
    'late_fee_paise',
    'late_fee_mode',
    'late_fee_cap_paise',
    'sort_order',
])]
class FeeInstallment extends Model
{
    /** @use HasFactory<FeeInstallmentFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'grace_days' => 0,
        'late_fee_paise' => 0,
        'late_fee_mode' => LateFeeMode::Flat,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_date' => DateOnly::class,
            'grace_days' => 'integer',
            'late_fee_paise' => 'integer',
            'late_fee_mode' => LateFeeMode::class,
            'late_fee_cap_paise' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Order instalments chronologically by sort_order.
     *
     * @param  Builder<FeeInstallment>  $query
     * @return Builder<FeeInstallment>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('due_date');
    }

    /**
     * Resolve the end date of this instalment's billing period (next instalment's due_date, or academic year ends_on).
     *
     * @param  Collection<int, FeeInstallment>  $sortedYearInstallments
     */
    public function periodEndDate(Collection $sortedYearInstallments, AcademicYear $academicYear): CarbonImmutable
    {
        $foundCurrent = false;

        foreach ($sortedYearInstallments as $candidate) {
            if ($foundCurrent) {
                return $candidate->due_date->startOfDay();
            }

            if ($candidate->id === $this->id) {
                $foundCurrent = true;
            }
        }

        return $academicYear->ends_on->startOfDay();
    }

    /**
     * Determine whether this instalment charges any late fee at all.
     */
    public function chargesLateFee(): bool
    {
        return $this->late_fee_paise > 0;
    }

    /**
     * Calculate the late fee owed on a charge of this instalment that fell due on `$dueDate`, as of `$asOf`.
     *
     * Nothing is owed until the grace period after the due date is over. After that, a flat late fee is
     * charged once; a per-day fee counts each day after the grace period; a per-month fee counts each
     * month or part month after it. The optional cap limits the total.
     */
    public function lateFeeFor(CarbonImmutable $dueDate, CarbonImmutable $asOf): int
    {
        if (! $this->chargesLateFee()) {
            return 0;
        }

        $graceEnd = $dueDate->startOfDay()->addDays($this->grace_days);
        $asOfDay = $asOf->startOfDay();

        if (! $asOfDay->greaterThan($graceEnd)) {
            return 0;
        }

        $lateFeePaise = match ($this->late_fee_mode) {
            LateFeeMode::Flat => $this->late_fee_paise,
            LateFeeMode::PerDay => $this->late_fee_paise * (int) $graceEnd->diffInDays($asOfDay),
            LateFeeMode::PerMonth => $this->late_fee_paise * self::monthsOrPartMonthsBetween($graceEnd, $asOfDay),
        };

        if ($this->late_fee_cap_paise !== null && $this->late_fee_cap_paise > 0) {
            return min($lateFeePaise, $this->late_fee_cap_paise);
        }

        return $lateFeePaise;
    }

    /**
     * Count the months or part months from `$start` (exclusive) to `$end`; at least one when `$end` is later.
     */
    private static function monthsOrPartMonthsBetween(CarbonImmutable $start, CarbonImmutable $end): int
    {
        $months = 1;

        while ($start->addMonthsNoOverflow($months)->lessThan($end)) {
            $months++;
        }

        return $months;
    }

    /**
     * Get the academic year this instalment belongs to.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the structure lines referencing this instalment.
     *
     * @return HasMany<FeeStructureLine, $this>
     */
    public function structureLines(): HasMany
    {
        return $this->hasMany(FeeStructureLine::class);
    }

    /**
     * Get fee charges generated for this billing instalment.
     *
     * @return HasMany<FeeCharge, $this>
     */
    public function feeCharges(): HasMany
    {
        return $this->hasMany(FeeCharge::class);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted instalment state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->academic_year_id,
            $this->name,
            $this->due_date->toDateString(),
            $this->grace_days,
            $this->late_fee_paise,
            $this->late_fee_mode->value,
            $this->late_fee_cap_paise,
            $this->sort_order,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }
}
