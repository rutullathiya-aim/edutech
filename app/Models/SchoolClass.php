<?php

namespace App\Models;

use App\Enums\SchoolClassStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonImmutable;
use Database\Factories\SchoolClassFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * School-scoped class level (e.g. Nursery, Class 5, Class 12) ordered for promotion and setup.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $short_name
 * @property int $sort_order
 * @property SchoolClassStatus $status
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 */
#[Fillable([
    'name',
    'short_name',
    'sort_order',
])]
class SchoolClass extends Model
{
    /** @use HasFactory<SchoolClassFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'classes';

    /**
     * Minimum valid class sort order.
     */
    public const int MIN_SORT_ORDER = 0;

    /**
     * Maximum valid class sort order.
     */
    public const int MAX_SORT_ORDER = 50;

    /**
     * Relations whose tables reference a class; linked records prevent renaming once they exist.
     *
     * A schema test fails when a table gains a class_id column without being listed here.
     *
     * @var list<string>
     */
    public const array LINKED_RELATIONS = [
        'sections',
        'classSubjects',
        'feeStructureLines',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => SchoolClassStatus::Active->value,
    ];

    /**
     * Memoized result of hasLinkedData() to avoid duplicate queries per request.
     */
    protected ?bool $hasLinkedDataMemo = null;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (SchoolClass $schoolClass): void {
            $attributes = $schoolClass->getAttributes();
            $rawName = $attributes['name'] ?? null;
            $rawSortOrder = $attributes['sort_order'] ?? null;
            $rawStatus = $attributes['status'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('A class name is required.');
            }

            if (
                ! is_int($rawSortOrder)
                && ! (is_string($rawSortOrder) && preg_match('/^-?\d+\z/', trim($rawSortOrder)) === 1)
            ) {
                throw new InvalidArgumentException('A valid integer sort order is required for a class.');
            }

            if (
                ! $rawStatus instanceof SchoolClassStatus
                && (! is_string($rawStatus) || SchoolClassStatus::tryFrom($rawStatus) === null)
            ) {
                throw new InvalidArgumentException('A valid class status is required.');
            }

            $sortOrder = $schoolClass->sort_order;

            if ($sortOrder < self::MIN_SORT_ORDER || $sortOrder > self::MAX_SORT_ORDER) {
                throw new InvalidArgumentException(
                    'The class sort order must be between '.self::MIN_SORT_ORDER.' and '.self::MAX_SORT_ORDER.'.',
                );
            }
        });

        static::deleting(function (SchoolClass $schoolClass): void {
            if ($schoolClass->isInactive()) {
                throw new LogicException('An inactive class cannot be deleted.');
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
            'sort_order' => 'integer',
            'status' => SchoolClassStatus::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Configure activity logging options for the class.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('school_class')
            ->logOnly(['name', 'short_name', 'sort_order', 'status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get all sections belonging to this class.
     *
     * @return HasMany<Section, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class, 'class_id');
    }

    /**
     * Get all curriculum subject assignments belonging to this class.
     *
     * @return HasMany<ClassSubject, $this>
     */
    public function classSubjects(): HasMany
    {
        return $this->hasMany(ClassSubject::class, 'class_id');
    }

    /**
     * Get all fee structure lines configured for this class.
     *
     * @return HasMany<FeeStructureLine, $this>
     */
    public function feeStructureLines(): HasMany
    {
        return $this->hasMany(FeeStructureLine::class, 'class_id');
    }

    /**
     * Determine whether any school data already references this class in a single short-circuiting query.
     * Result is memoized per model instance to avoid duplicate queries in the same request.
     * Memo is cleared on refresh() to prevent stale results.
     */
    public function hasLinkedData(): bool
    {
        if (! $this->exists || $this->getKey() === null) {
            return false;
        }

        if (isset($this->hasLinkedDataMemo)) {
            return $this->hasLinkedDataMemo;
        }

        $clauses = [];
        $bindings = [];

        foreach (self::LINKED_RELATIONS as $relation) {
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

        return $this->hasLinkedDataMemo = (bool) ($row->has_linked_data ?? false);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted class state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->name,
            $this->short_name,
            $this->sort_order,
            $this->status->value,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Determine whether the class is currently active.
     */
    public function isActive(): bool
    {
        return $this->status === SchoolClassStatus::Active;
    }

    /**
     * Determine whether the class has been marked inactive.
     */
    public function isInactive(): bool
    {
        return $this->status === SchoolClassStatus::Inactive;
    }

    /**
     * Refresh the model from the database, clearing any memoized state.
     */
    public function refresh(): static
    {
        $this->hasLinkedDataMemo = null;

        return parent::refresh();
    }

    /**
     * Refresh the model for update (lock for update), clearing any memoized state.
     */
    public function refreshForUpdate(): static
    {
        $this->hasLinkedDataMemo = null;

        return parent::refreshForUpdate();
    }

    /**
     * Scope a query to only include active classes.
     *
     * @param  Builder<SchoolClass>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', SchoolClassStatus::Active->value);
    }

    /**
     * Scope a query to order classes by their display/promotion sequence.
     *
     * @param  Builder<SchoolClass>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name')->orderBy('id');
    }

    /**
     * Get the query for one of the class-linked relations listed in LINKED_RELATIONS.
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
