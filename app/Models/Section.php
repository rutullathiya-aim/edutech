<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonImmutable;
use Database\Factories\SectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Represents an academic-year class section (e.g. Class 5 - A) with optional capacity, room, and class teacher.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $class_id
 * @property string $name
 * @property int|null $capacity
 * @property string|null $room
 * @property string|null $class_teacher_user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 * @property-read SchoolClass $schoolClass
 * @property-read User|null $classTeacher
 */
#[Fillable([
    'name',
    'capacity',
    'room',
    'academic_year_id',
    'class_id',
])]
class Section extends Model
{
    /** @use HasFactory<SectionFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * Relations whose tables reference a section; linked records lock class and section name and block deletion.
     *
     * A schema test fails when a table gains a section_id column without being listed here or in DEPENDENT_RELATIONS.
     *
     * @var list<string>
     */
    public const array LINKED_RELATIONS = [
        'enrollments',
        'attendanceSessions',
    ];

    /**
     * Relations whose rows only describe the section, such as who teaches each subject, and are deleted along with it.
     *
     * They neither lock the section's class and name nor block deleting the section.
     *
     * @var list<string>
     */
    public const array DEPENDENT_RELATIONS = [
        'teachingAssignments',
    ];

    /**
     * Minimum valid section capacity.
     */
    public const int MIN_CAPACITY = 1;

    /**
     * Maximum valid section capacity.
     */
    public const int MAX_CAPACITY = 200;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Section $section): void {
            if ($section->exists && $section->isDirty('academic_year_id')) {
                /** @var string|null $originalYearId */
                $originalYearId = $section->getOriginal('academic_year_id');

                if ($originalYearId !== null && $section->resolveParentModel(AcademicYear::class, $originalYearId)?->isClosed()) {
                    throw new LogicException('Cannot modify a section belonging to a closed academic year.');
                }
            }

            if ($section->resolveParentModel(AcademicYear::class, $section->academic_year_id)?->isClosed()) {
                throw new LogicException('Cannot save a section in a closed academic year.');
            }

            if ((! $section->exists || $section->isDirty('class_id')) && $section->resolveParentModel(SchoolClass::class, $section->class_id)?->isInactive()) {
                throw new LogicException('Cannot assign an inactive class to a section.');
            }

            $attributes = $section->getAttributes();
            $rawName = $attributes['name'] ?? null;
            $rawCapacity = $attributes['capacity'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('A section name is required.');
            }

            if ($rawCapacity !== null) {
                if (
                    ! is_int($rawCapacity)
                    && ! (is_string($rawCapacity) && preg_match('/^-?\d+\z/', trim($rawCapacity)) === 1)
                ) {
                    throw new InvalidArgumentException('A valid integer capacity is required for a section.');
                }

                $capacity = $section->capacity;

                if ($capacity < self::MIN_CAPACITY || $capacity > self::MAX_CAPACITY) {
                    throw new InvalidArgumentException(
                        'The section capacity must be between '.self::MIN_CAPACITY.' and '.self::MAX_CAPACITY.'.',
                    );
                }
            }
        });

        static::deleting(function (Section $section): void {
            /** @var string|null $persistedYearId */
            $persistedYearId = $section->getOriginal('academic_year_id') ?? $section->academic_year_id;

            if ($section->resolveParentModel(AcademicYear::class, $persistedYearId)?->isClosed()) {
                throw new LogicException('Cannot delete a section in a closed academic year.');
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
            'capacity' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Configure activity logging options for the section.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('section')
            ->logOnly(['name', 'capacity', 'room', 'academic_year_id', 'class_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the academic year this section belongs to.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the class this section belongs to.
     *
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * Get the class teacher assigned to this section, if any.
     *
     * @return BelongsTo<User, $this>
     */
    public function classTeacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'class_teacher_user_id');
    }

    /**
     * Get all student enrollments assigned to this section.
     *
     * @return HasMany<Enrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /**
     * Get all attendance sessions recorded for this section.
     *
     * @return HasMany<AttendanceSession, $this>
     */
    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class);
    }

    /**
     * Get who teaches each subject to this section.
     *
     * @return HasMany<TeachingAssignment, $this>
     */
    public function teachingAssignments(): HasMany
    {
        return $this->hasMany(TeachingAssignment::class);
    }

    /**
     * Determine whether any school data already references this section in a single short-circuiting query.
     */
    public function hasLinkedData(): bool
    {
        if (! $this->exists || $this->getKey() === null) {
            return false;
        }

        $schoolId = $this->getAttribute('school_id');
        $clauses = [];
        $bindings = [];

        foreach (self::LINKED_RELATIONS as $relation) {
            $subQuery = $this->linkedRecords($relation, $schoolId)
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
     * Build a deterministic optimistic-concurrency version token for this persisted section state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->academic_year_id,
            $this->class_id,
            $this->name,
            $this->capacity,
            $this->room,
            $this->class_teacher_user_id,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Scope a query to order sections alphabetically by name.
     *
     * @param  Builder<Section>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('name')->orderBy('id');
    }

    /**
     * Get the query for one of the section-linked relations listed in LINKED_RELATIONS.
     *
     * @return HasMany<Model, $this>
     */
    private function linkedRecords(string $relation, mixed $schoolId): HasMany
    {
        /** @var HasMany<Model, $this> $records */
        $records = $this->{$relation}();

        if (is_string($schoolId) && $schoolId !== '') {
            $records->withoutGlobalScope(SchoolScope::class)
                ->where($records->getRelated()->qualifyColumn('school_id'), $schoolId);
        }

        return $records;
    }
}
