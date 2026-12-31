<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\ExamPaperFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One subject a class writes in an exam, with its date, pass marks, and the parts its marks are split into.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $exam_id
 * @property string $exam_class_id
 * @property string $subject_id
 * @property CarbonImmutable|null $exam_date
 * @property int|null $pass_marks
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read Exam $exam
 * @property-read ExamClass $examClass
 * @property-read Subject $subject
 * @property-read Collection<int, ExamPaperComponent> $components
 */
#[Fillable([
    'academic_year_id',
    'exam_id',
    'exam_class_id',
    'subject_id',
    'exam_date',
    'pass_marks',
])]
class ExamPaper extends Model
{
    /** @use HasFactory<ExamPaperFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The most parts one paper's marks can be split into.
     */
    public const int MAX_COMPONENTS = 5;

    /**
     * Name of the single part a paper has when its marks are not split.
     */
    public const string DEFAULT_COMPONENT_NAME = 'Total';

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (ExamPaper $paper): void {
            if (
                $paper->exists
                && ($paper->isDirty('academic_year_id') || $paper->isDirty('exam_id') || $paper->isDirty('exam_class_id') || $paper->isDirty('subject_id'))
            ) {
                throw new LogicException('An exam paper cannot move to another exam, class, or subject.');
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
            'exam_date' => DateOnly::class,
            'pass_marks' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Configure activity logging options for the exam paper.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('exam')
            ->logOnly(['exam_id', 'exam_class_id', 'subject_id', 'exam_date', 'pass_marks'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the exam the paper belongs to.
     *
     * @return BelongsTo<Exam, $this>
     */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /**
     * Get the exam class that writes the paper.
     *
     * @return BelongsTo<ExamClass, $this>
     */
    public function examClass(): BelongsTo
    {
        return $this->belongsTo(ExamClass::class);
    }

    /**
     * Get the subject the paper tests.
     *
     * @return BelongsTo<Subject, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /**
     * Get the parts the paper's marks are split into, in display order.
     *
     * @return HasMany<ExamPaperComponent, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(ExamPaperComponent::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * Get the paper's maximum marks, adding up the components already loaded on it.
     */
    public function maxMarks(): int
    {
        return (int) $this->components->sum('max_marks');
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this paper and its loaded components.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->subject_id,
            $this->exam_date?->toDateString(),
            $this->pass_marks,
            $this->components->map(static fn (ExamPaperComponent $component): array => [
                $component->id,
                $component->name,
                $component->max_marks,
                $component->pass_marks,
                $component->sort_order,
            ])->all(),
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }
}
