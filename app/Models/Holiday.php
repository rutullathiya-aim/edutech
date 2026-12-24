<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\HolidayType;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Support\IndianDate;
use Carbon\CarbonImmutable;
use Database\Factories\HolidayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Represents a declared single-day or multi-day school holiday within an academic year.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property string $name
 * @property HolidayType $type
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 */
#[Fillable([
    'academic_year_id',
    'starts_on',
    'ends_on',
    'name',
    'type',
])]
class Holiday extends Model
{
    /** @use HasFactory<HolidayFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => HolidayType::General->value,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Holiday $holiday): void {
            if ($holiday->exists && $holiday->isDirty('academic_year_id')) {
                /** @var string|null $originalYearId */
                $originalYearId = $holiday->getOriginal('academic_year_id');

                if ($originalYearId !== null && $holiday->resolveParentModel(AcademicYear::class, $originalYearId)?->isClosed()) {
                    throw new LogicException('Cannot modify a holiday belonging to a closed academic year.');
                }
            }

            if ($holiday->resolveParentModel(AcademicYear::class, $holiday->academic_year_id)?->isClosed()) {
                throw new LogicException('Cannot save a holiday in a closed academic year.');
            }

            $attributes = $holiday->getAttributes();
            $rawName = $attributes['name'] ?? null;
            $rawStartsOn = $attributes['starts_on'] ?? null;
            $rawEndsOn = $attributes['ends_on'] ?? null;
            $rawType = $attributes['type'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('A holiday name is required.');
            }

            if (
                $rawStartsOn === null
                || (is_string($rawStartsOn) && trim($rawStartsOn) === '')
                || $rawEndsOn === null
                || (is_string($rawEndsOn) && trim($rawEndsOn) === '')
            ) {
                throw new InvalidArgumentException('Both start date and end date are required for a holiday.');
            }

            if ($holiday->ends_on->lessThan($holiday->starts_on)) {
                throw new InvalidArgumentException('The holiday end date must be on or after the start date.');
            }

            if (
                ! $rawType instanceof HolidayType
                && (! is_string($rawType) || HolidayType::tryFrom($rawType) === null)
            ) {
                throw new InvalidArgumentException('A valid holiday type is required.');
            }
        });

        static::deleting(function (Holiday $holiday): void {
            /** @var string|null $persistedYearId */
            $persistedYearId = $holiday->getOriginal('academic_year_id') ?? $holiday->academic_year_id;

            if ($holiday->resolveParentModel(AcademicYear::class, $persistedYearId)?->isClosed()) {
                throw new LogicException('Cannot delete a holiday in a closed academic year.');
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
            'starts_on' => DateOnly::class,
            'ends_on' => DateOnly::class,
            'type' => HolidayType::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Configure activity logging options for holidays.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('holiday')
            ->logOnly(['academic_year_id', 'starts_on', 'ends_on', 'name', 'type'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the academic year this holiday belongs to.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Determine whether this holiday is classified as a general holiday.
     */
    public function isGeneral(): bool
    {
        return $this->type === HolidayType::General;
    }

    /**
     * Determine whether this holiday is classified as a vacation.
     */
    public function isVacation(): bool
    {
        return $this->type === HolidayType::Vacation;
    }

    /**
     * Determine whether this holiday spans multiple calendar days.
     */
    public function isMultiDay(): bool
    {
        return ! $this->starts_on->isSameDay($this->ends_on);
    }

    /**
     * Count the inclusive number of calendar days covered by this holiday.
     */
    public function dayCount(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }

    /**
     * Format the holiday date or inclusive date range using Indian dd/mm/yyyy format.
     */
    public function formattedDateRange(): string
    {
        $start = IndianDate::format($this->starts_on);

        if (! $this->isMultiDay()) {
            return $start;
        }

        return "{$start} – ".IndianDate::format($this->ends_on);
    }

    /**
     * Format the inclusive holiday duration as a singular or plural day count.
     */
    public function formattedDuration(): string
    {
        $days = $this->dayCount();

        return trans_choice('{1} :count day|[2,*] :count days', $days, ['count' => $days]);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted holiday state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->academic_year_id,
            $this->starts_on->toDateString(),
            $this->ends_on->toDateString(),
            $this->name,
            $this->type->value,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Scope a query to order holidays chronologically by start date, end date, and name.
     *
     * @param  Builder<Holiday>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('starts_on')->orderBy('ends_on')->orderBy('name')->orderBy('id');
    }

    /**
     * Scope a query to holidays covering a given YYYY-MM-DD calendar date.
     *
     * @param  Builder<Holiday>  $query
     */
    public function scopeCoveringDate(Builder $query, string $dateString): void
    {
        $query->where('starts_on', '<=', $dateString)
            ->where('ends_on', '>=', $dateString);
    }

    /**
     * Scope a query to holidays overlapping the inclusive [startsOn, endsOn] date range.
     *
     * @param  Builder<Holiday>  $query
     */
    public function scopeOverlappingRange(Builder $query, string $startsOn, string $endsOn): void
    {
        $query->where('starts_on', '<=', $endsOn)
            ->where('ends_on', '>=', $startsOn);
    }
}
