<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\AcademicYearStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Database\Factories\AcademicYearFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Represents a school academic year, its lifecycle state, and year-bounded records.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property bool $is_current
 * @property int|null $current_flag
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 */
#[Fillable([
    'name',
    'starts_on',
    'ends_on',
])]
class AcademicYear extends Model
{
    /** @use HasFactory<AcademicYearFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * Whether whileReopening() is running, which lets the closed-year guard accept clearing closed_at.
     */
    private static bool $isReopeningClosedYear = false;

    /**
     * Relations whose tables reference an academic year, mapped to the date columns that must stay inside the year.
     *
     * A schema test fails when a table gains an academic_year_id column without being listed here. Records dated
     * outside the year on purpose, such as bounce or late-fee charges raised after it ends, never block a date change.
     *
     * @var array<string, list<string>>
     */
    public const array LINKED_RECORD_DATE_COLUMNS = [
        'sections' => [],
        'enrollments' => ['enrolled_on', 'left_on'],
        'holidays' => ['starts_on', 'ends_on'],
        'attendanceSessions' => ['date'],
        'feeInstallments' => ['due_date'],
        'feeStructureLines' => [],
        'feeCharges' => ['due_date'],
        'feeReceipts' => ['paid_on'],
        'feeRefunds' => ['refunded_on'],
        'receiptSequences' => [],
        'exams' => [],
        'examPapers' => ['exam_date'],
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_current' => false,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (AcademicYear $academicYear): void {
            if ($academicYear->is_current && $academicYear->isClosed()) {
                throw new LogicException('A closed academic year cannot be marked as current.');
            }

            $changedColumns = array_values(array_diff(array_keys($academicYear->getDirty()), ['updated_at']));
            // Reopening (clearing closed_at and nothing else) is the one change a closed year accepts, and only inside
            // whileReopening(), which the Owner's reopen action uses.
            $isReopening = self::$isReopeningClosedYear && $changedColumns === ['closed_at'] && $academicYear->closed_at === null;

            if (
                $academicYear->exists
                && $academicYear->getOriginal('closed_at') !== null
                && $changedColumns !== []
                && ! $isReopening
            ) {
                throw new LogicException('A closed academic year cannot be modified.');
            }

            $attributes = $academicYear->getAttributes();
            $rawName = $attributes['name'] ?? null;
            $rawStartsOn = $attributes['starts_on'] ?? null;
            $rawEndsOn = $attributes['ends_on'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('An academic year name is required.');
            }

            if (
                $rawStartsOn === null
                || (is_string($rawStartsOn) && trim($rawStartsOn) === '')
                || $rawEndsOn === null
                || (is_string($rawEndsOn) && trim($rawEndsOn) === '')
            ) {
                throw new InvalidArgumentException('Both start date and end date are required for an academic year.');
            }

            if ($academicYear->ends_on->lessThanOrEqualTo($academicYear->starts_on)) {
                throw new InvalidArgumentException('The academic year end date must be after the start date.');
            }
        });

        static::deleting(function (AcademicYear $academicYear): void {
            if ($academicYear->is_current) {
                throw new LogicException('The current academic year cannot be deleted.');
            }

            if ($academicYear->isClosed()) {
                throw new LogicException('A closed academic year cannot be deleted.');
            }
        });
    }

    /**
     * Run the callback with the closed-year guard letting a year's closed_at be cleared, for the Owner's reopen action.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function whileReopening(Closure $callback): mixed
    {
        self::$isReopeningClosedYear = true;

        try {
            return $callback();
        } finally {
            self::$isReopeningClosedYear = false;
        }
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
            'is_current' => 'boolean',
            'current_flag' => 'integer',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Configure activity logging options for the academic year.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('academic_year')
            ->logOnly(['name', 'starts_on', 'ends_on', 'is_current', 'closed_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get all sections belonging to this academic year.
     *
     * @return HasMany<Section, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class);
    }

    /**
     * Get all student enrollments in this academic year.
     *
     * @return HasMany<Enrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /**
     * Get all school holidays recorded within this academic year.
     *
     * @return HasMany<Holiday, $this>
     */
    public function holidays(): HasMany
    {
        return $this->hasMany(Holiday::class);
    }

    /**
     * Get all attendance sessions recorded within this academic year.
     *
     * @return HasMany<AttendanceSession, $this>
     */
    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class);
    }

    /**
     * Get all fee instalments configured for this academic year.
     *
     * @return HasMany<FeeInstallment, $this>
     */
    public function feeInstallments(): HasMany
    {
        return $this->hasMany(FeeInstallment::class);
    }

    /**
     * Get all class fee structure lines configured for this academic year.
     *
     * @return HasMany<FeeStructureLine, $this>
     */
    public function feeStructureLines(): HasMany
    {
        return $this->hasMany(FeeStructureLine::class);
    }

    /**
     * Get all student fee charges billed in this academic year.
     *
     * @return HasMany<FeeCharge, $this>
     */
    public function feeCharges(): HasMany
    {
        return $this->hasMany(FeeCharge::class);
    }

    /**
     * Get all fee receipts recorded for this academic year.
     *
     * @return HasMany<FeeReceipt, $this>
     */
    public function feeReceipts(): HasMany
    {
        return $this->hasMany(FeeReceipt::class);
    }

    /**
     * Get all fee refund vouchers recorded in this academic year.
     *
     * @return HasMany<FeeRefund, $this>
     */
    public function feeRefunds(): HasMany
    {
        return $this->hasMany(FeeRefund::class);
    }

    /**
     * Get all receipt sequence counters for this academic year.
     *
     * @return HasMany<ReceiptSequence, $this>
     */
    public function receiptSequences(): HasMany
    {
        return $this->hasMany(ReceiptSequence::class);
    }

    /**
     * Get all exams held in this academic year.
     *
     * @return HasMany<Exam, $this>
     */
    public function exams(): HasMany
    {
        return $this->hasMany(Exam::class);
    }

    /**
     * Get all exam papers scheduled in this academic year.
     *
     * @return HasMany<ExamPaper, $this>
     */
    public function examPapers(): HasMany
    {
        return $this->hasMany(ExamPaper::class);
    }

    /**
     * Determine whether any school data already references this academic year in a single short-circuiting query.
     */
    public function hasLinkedData(): bool
    {
        if (! $this->exists || $this->getKey() === null) {
            return false;
        }

        $clauses = [];
        $bindings = [];

        foreach (array_keys(self::LINKED_RECORD_DATE_COLUMNS) as $relation) {
            $subQuery = $this->linkedRecords($relation)
                ->selectRaw('1')
                ->limit(1)
                ->toBase();

            $clauses[] = 'EXISTS ('.$subQuery->toSql().')';
            array_push($bindings, ...$subQuery->getBindings());
        }

        /** @var object{has_linked_data?: mixed}|null $row */
        $row = $this->getConnection()->selectOne(
            'SELECT ('.implode(' OR ', $clauses).') AS has_linked_data',
            $bindings,
        );

        return (bool) ($row->has_linked_data ?? false);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted academic year state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->name,
            $this->starts_on->toDateString(),
            $this->ends_on->toDateString(),
            $this->status()->value,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Find any dated records that would fall outside the proposed [startsOn, endsOn] bounds in at most one query.
     *
     * @return array{earliest_before_start: CarbonImmutable|null, latest_after_end: CarbonImmutable|null}
     */
    public function strandedDateBounds(string $startsOn, string $endsOn): array
    {
        $newStart = CarbonImmutable::createFromFormat('!Y-m-d', $startsOn);
        $newEnd = CarbonImmutable::createFromFormat('!Y-m-d', $endsOn);

        if (! $newStart instanceof CarbonImmutable || $newStart->toDateString() !== $startsOn) {
            throw new InvalidArgumentException('The start date must use the Y-m-d format.');
        }

        if (! $newEnd instanceof CarbonImmutable || $newEnd->toDateString() !== $endsOn) {
            throw new InvalidArgumentException('The end date must use the Y-m-d format.');
        }

        if (! $this->exists || $this->getKey() === null) {
            return [
                'earliest_before_start' => null,
                'latest_after_end' => null,
            ];
        }

        $currentStart = $this->starts_on->toDateString();
        $currentEnd = $this->ends_on->toDateString();

        // If the new range fully contains the current range (expanding or same), no records can be stranded.
        // This avoids building and executing the batched subqueries unnecessarily.
        if ($startsOn <= $currentStart && $endsOn >= $currentEnd) {
            return [
                'earliest_before_start' => null,
                'latest_after_end' => null,
            ];
        }

        $currentEndExclusive = $this->ends_on->addDay()->toDateString();
        $newEndExclusive = $newEnd->addDay()->toDateString();

        $earliestFrom = $currentStart;
        $earliestBefore = min($newStart->toDateString(), $currentEndExclusive);

        $latestFrom = max($newEndExclusive, $currentStart);
        $latestBefore = $currentEndExclusive;

        return $this->findStrandedDateBounds(
            earliestFrom: $earliestFrom < $earliestBefore ? $earliestFrom : null,
            earliestBefore: $earliestFrom < $earliestBefore ? $earliestBefore : null,
            latestFrom: $latestFrom < $latestBefore ? $latestFrom : null,
            latestBefore: $latestFrom < $latestBefore ? $latestBefore : null,
        );
    }

    /**
     * Get the derived lifecycle status of the academic year.
     */
    public function status(): AcademicYearStatus
    {
        if ($this->isClosed()) {
            return AcademicYearStatus::Closed;
        }

        if ($this->is_current) {
            return AcademicYearStatus::Current;
        }

        return AcademicYearStatus::Open;
    }

    /**
     * Determine whether the academic year has been closed.
     */
    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * Resolve the effective enrollment date within this academic year's bounds.
     *
     * Compares calendar dates rather than moments and uses the later of the admission date and starts_on, capped at ends_on.
     */
    public function resolveEnrollmentDate(CarbonInterface|string $admissionDate): CarbonImmutable
    {
        if (is_string($admissionDate) && trim($admissionDate) === '') {
            throw new InvalidArgumentException('The admission date cannot be empty.');
        }

        $parsedDate = $admissionDate instanceof CarbonInterface
            ? CarbonImmutable::instance($admissionDate)
            : CarbonImmutable::parse($admissionDate);

        $dateString = $parsedDate->toDateString();
        $startString = $this->starts_on->toDateString();
        $endString = $this->ends_on->toDateString();

        $clamped = match (true) {
            $dateString < $startString => $startString,
            $dateString > $endString => $endString,
            default => $dateString,
        };

        $resolved = CarbonImmutable::createFromFormat('!Y-m-d', $clamped);

        return $resolved instanceof CarbonImmutable ? $resolved : $parsedDate->startOfDay();
    }

    /**
     * Scope a query to only include the current academic year.
     *
     * @param  Builder<AcademicYear>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->where('current_flag', 1);
    }

    /**
     * Scope a query to order academic years newest first.
     *
     * @param  Builder<AcademicYear>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderByDesc('starts_on')->orderByDesc('id');
    }

    /**
     * Find extreme stranded record dates across all year-linked tables in a single SQL round-trip.
     *
     * Ranges are half-open (>= day, < next day) so they use composite date indexes. Only bounds where dates
     * actually shrank generate subqueries.
     *
     * @return array{earliest_before_start: CarbonImmutable|null, latest_after_end: CarbonImmutable|null}
     */
    private function findStrandedDateBounds(
        ?string $earliestFrom,
        ?string $earliestBefore,
        ?string $latestFrom,
        ?string $latestBefore,
    ): array {
        $boundSpecs = [];

        if ($earliestFrom !== null && $earliestBefore !== null) {
            $boundSpecs[] = ['prefix' => 'e_', 'from' => $earliestFrom, 'before' => $earliestBefore, 'earliest' => true];
        }

        if ($latestFrom !== null && $latestBefore !== null) {
            $boundSpecs[] = ['prefix' => 'l_', 'from' => $latestFrom, 'before' => $latestBefore, 'earliest' => false];
        }

        if ($boundSpecs === []) {
            return [
                'earliest_before_start' => null,
                'latest_after_end' => null,
            ];
        }

        $selectParts = [];
        $bindings = [];
        $aliasesByPrefix = ['e_' => [], 'l_' => []];
        $index = 0;

        foreach (self::LINKED_RECORD_DATE_COLUMNS as $relation => $dateColumns) {
            foreach ($dateColumns as $dateColumn) {
                foreach ($boundSpecs as $spec) {
                    $alias = $spec['prefix'].$index;
                    $subQuery = $this->buildStrandedBoundQuery(
                        $relation,
                        $dateColumn,
                        $spec['from'],
                        $spec['before'],
                        $spec['earliest'],
                    );

                    $selectParts[] = '('.$subQuery->toSql().') AS '.$alias;
                    array_push($bindings, ...$subQuery->getBindings());
                    $aliasesByPrefix[$spec['prefix']][] = $alias;
                }

                $index++;
            }
        }

        /** @var object|null $row */
        $row = $this->getConnection()->selectOne('SELECT '.implode(', ', $selectParts), $bindings);
        $values = $row !== null ? get_object_vars($row) : [];

        return [
            'earliest_before_start' => $this->pickExtremeDate($values, $aliasesByPrefix['e_'], earliest: true),
            'latest_after_end' => $this->pickExtremeDate($values, $aliasesByPrefix['l_'], earliest: false),
        ];
    }

    /**
     * Build one half-open range query selecting the extreme stranded date for a relation column.
     */
    private function buildStrandedBoundQuery(
        string $relation,
        string $dateColumn,
        string $from,
        string $before,
        bool $earliest,
    ): QueryBuilder {
        $query = $this->linkedRecords($relation)
            ->where($dateColumn, '>=', $from)
            ->where($dateColumn, '<', $before)
            ->select($dateColumn);

        if ($earliest) {
            $query->orderBy($dateColumn);
        } else {
            $query->orderByDesc($dateColumn);
        }

        return $query->limit(1)->toBase();
    }

    /**
     * Parse and select the earliest or latest valid Y-m-d string from batched aggregate aliases.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $aliases
     */
    private function pickExtremeDate(array $values, array $aliases, bool $earliest): ?CarbonImmutable
    {
        $foundDate = null;

        foreach ($aliases as $alias) {
            $rawDate = $values[$alias] ?? null;

            if (! is_string($rawDate) || strlen($rawDate) < 10) {
                continue;
            }

            $date = substr($rawDate, 0, 10);

            if ($foundDate === null || ($earliest ? $date < $foundDate : $date > $foundDate)) {
                $foundDate = $date;
            }
        }

        if ($foundDate === null) {
            return null;
        }

        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $foundDate);

        return $parsedDate instanceof CarbonImmutable ? $parsedDate : null;
    }

    /**
     * Get the query for one of the year-linked relations listed in LINKED_RECORD_DATE_COLUMNS.
     *
     * @return HasMany<Model, $this>
     */
    private function linkedRecords(string $relation): HasMany
    {
        /** @var HasMany<Model, $this> $records */
        $records = $this->{$relation}();
        $schoolId = $this->getAttribute('school_id');

        if (is_string($schoolId) && $schoolId !== '') {
            $records->withoutGlobalScope(SchoolScope::class)
                ->where($records->getRelated()->qualifyColumn('school_id'), $schoolId);
        }

        return $records;
    }
}
