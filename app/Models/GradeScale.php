<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use App\Models\Scopes\SchoolScope;
use Carbon\CarbonImmutable;
use Database\Factories\GradeScaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A school's named grading scale: percentage bands that turn marks into grades such as A1 or B2.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property bool $is_default
 * @property int|null $default_flag
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read Collection<int, GradeScaleBand> $bands
 * @property-read Collection<int, ExamClass> $examClasses
 */
#[Fillable([
    'name',
])]
class GradeScale extends Model
{
    /** @use HasFactory<GradeScaleFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The fewest bands a scale may have.
     */
    public const int MIN_BANDS = 2;

    /**
     * The most bands a scale may have.
     */
    public const int MAX_BANDS = 12;

    /**
     * Name given to the standard scale every school starts with.
     */
    public const string STANDARD_NAME = 'CBSE';

    /**
     * The CBSE eight-point scale every school starts with: each grade and the lowest percentage that earns it.
     *
     * @var list<array{grade: string, min_percent: string}>
     */
    public const array STANDARD_BANDS = [
        ['grade' => 'A1', 'min_percent' => '91.00'],
        ['grade' => 'A2', 'min_percent' => '81.00'],
        ['grade' => 'B1', 'min_percent' => '71.00'],
        ['grade' => 'B2', 'min_percent' => '61.00'],
        ['grade' => 'C1', 'min_percent' => '51.00'],
        ['grade' => 'C2', 'min_percent' => '41.00'],
        ['grade' => 'D', 'min_percent' => '33.00'],
        ['grade' => 'E', 'min_percent' => '0.00'],
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_default' => false,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (GradeScale $scale): void {
            $rawName = $scale->getAttributes()['name'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('A grade scale name is required.');
            }

            $scale->name = trim($rawName);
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
            'is_default' => 'boolean',
            'default_flag' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Configure activity logging options for the grade scale.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('grade_scale')
            ->logOnly(['name', 'is_default'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the scale's bands, highest first.
     *
     * @return HasMany<GradeScaleBand, $this>
     */
    public function bands(): HasMany
    {
        return $this->hasMany(GradeScaleBand::class)
            ->orderByDesc('min_percent')
            ->orderBy('id');
    }

    /**
     * Get the exam classes graded on this scale.
     *
     * @return HasMany<ExamClass, $this>
     */
    public function examClasses(): HasMany
    {
        return $this->hasMany(ExamClass::class);
    }

    /**
     * Determine whether a final exam grades its results on this scale, which freezes the scale's grades.
     *
     * An exam is final once it is locked or its academic year is closed.
     */
    public function isUsedByFinalExam(): bool
    {
        return ExamClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school_id)
            ->where('grade_scale_id', $this->id)
            ->whereHas('exam', static fn (Builder $examQuery) => $examQuery
                ->withoutGlobalScope(SchoolScope::class)
                ->where(static fn (Builder $finalQuery) => $finalQuery
                    ->whereNotNull('locked_at')
                    ->orWhereHas('academicYear', static fn (Builder $yearQuery) => $yearQuery
                        ->withoutGlobalScope(SchoolScope::class)
                        ->whereNotNull('closed_at'))))
            ->exists();
    }

    /**
     * Get the grade a percentage earns, reading the bands already loaded on this scale.
     *
     * Returns null only when no band starts at or below the percentage, which saved scales prevent by starting at zero.
     */
    public function gradeFor(float $percent): ?string
    {
        foreach ($this->bands as $band) {
            if ($percent >= (float) $band->min_percent) {
                return $band->grade;
            }
        }

        return null;
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this scale and its loaded bands.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->name,
            $this->is_default,
            $this->bands->map(static fn (GradeScaleBand $band): array => [$band->grade, $band->min_percent])->all(),
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Scope a query to list the default scale first, then the rest by name.
     *
     * @param  Builder<GradeScale>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderByDesc('is_default')->orderBy('name')->orderBy('id');
    }
}
