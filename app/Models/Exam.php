<?php

namespace App\Models;

use App\Enums\ExamTerm;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\ExamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 * An exam held in an academic year, such as Periodic Test 1 or the Half-Yearly, with the classes and papers it covers.
 *
 * A locked exam's marks are final: nobody can enter or change them until a manager unlocks it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $name
 * @property ExamTerm|null $term
 * @property CarbonImmutable|null $locked_at
 * @property string|null $locked_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 * @property-read User|null $lockedBy
 * @property-read Collection<int, ExamClass> $examClasses
 * @property-read Collection<int, ExamPaper> $papers
 */
#[Fillable([
    'academic_year_id',
    'name',
    'term',
])]
class Exam extends Model
{
    /** @use HasFactory<ExamFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Exam $exam): void {
            if ($exam->exists && $exam->isDirty('academic_year_id')) {
                throw new LogicException('An exam cannot move to another academic year.');
            }

            $rawName = $exam->getAttributes()['name'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('An exam name is required.');
            }

            $exam->name = trim($rawName);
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
            'term' => ExamTerm::class,
            'locked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Configure activity logging options for the exam.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('exam')
            ->logOnly(['name', 'term', 'academic_year_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the academic year the exam is held in.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the classes the exam covers.
     *
     * @return HasMany<ExamClass, $this>
     */
    public function examClasses(): HasMany
    {
        return $this->hasMany(ExamClass::class);
    }

    /**
     * Get every paper in the exam across its classes.
     *
     * @return HasMany<ExamPaper, $this>
     */
    public function papers(): HasMany
    {
        return $this->hasMany(ExamPaper::class);
    }

    /**
     * Get the user who locked the exam's marks, if it is locked.
     *
     * @return BelongsTo<User, $this>
     */
    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    /**
     * Get the loaded exam classes in class order, reading each one's loaded school class.
     *
     * @return Collection<int, ExamClass>
     */
    public function examClassesInClassOrder(): Collection
    {
        return $this->examClasses
            ->sortBy([
                static fn (ExamClass $first, ExamClass $second): int => $first->schoolClass->sort_order <=> $second->schoolClass->sort_order,
                static fn (ExamClass $first, ExamClass $second): int => strnatcasecmp($first->schoolClass->name, $second->schoolClass->name),
            ])
            ->values();
    }

    /**
     * Determine whether the exam's marks are locked as final.
     */
    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted exam state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->academic_year_id,
            $this->name,
            $this->term?->value,
            $this->locked_at?->format('U.u') ?? '',
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Scope a query to list exams in the order they were set up.
     *
     * @param  Builder<Exam>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('created_at')->orderBy('id');
    }
}
