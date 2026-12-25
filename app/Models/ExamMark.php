<?php

namespace App\Models;

use App\Enums\ExamMarkStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\ExamMarkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/**
 * One student's result in one paper component: marks when present, or absent or exempt without marks.
 *
 * Marks are written in bulk by the marks entry action, which logs each save with what changed.
 *
 * @property string $id
 * @property string $school_id
 * @property string $exam_paper_component_id
 * @property string $enrollment_id
 * @property ExamMarkStatus $status
 * @property string|null $marks
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read ExamPaperComponent $component
 * @property-read Enrollment $enrollment
 */
#[Fillable([
    'exam_paper_component_id',
    'enrollment_id',
    'status',
    'marks',
])]
class ExamMark extends Model
{
    /** @use HasFactory<ExamMarkFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (ExamMark $mark): void {
            if ($mark->exists && ($mark->isDirty('exam_paper_component_id') || $mark->isDirty('enrollment_id'))) {
                throw new LogicException('A mark cannot move to another component or student.');
            }

            $rawStatus = $mark->getAttributes()['status'] ?? null;
            $status = is_string($rawStatus) ? ExamMarkStatus::tryFrom($rawStatus) : null;

            if (! $status instanceof ExamMarkStatus) {
                throw new InvalidArgumentException('A valid mark status is required.');
            }

            $hasMarks = $mark->marks !== null;

            if ($status === ExamMarkStatus::Present ? ! $hasMarks : $hasMarks) {
                throw new InvalidArgumentException('Only a present student has marks.');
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
            'status' => ExamMarkStatus::class,
            'marks' => 'decimal:2',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Get the paper component the mark is for.
     *
     * @return BelongsTo<ExamPaperComponent, $this>
     */
    public function component(): BelongsTo
    {
        return $this->belongsTo(ExamPaperComponent::class, 'exam_paper_component_id');
    }

    /**
     * Get the enrollment of the student the mark belongs to.
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }
}
