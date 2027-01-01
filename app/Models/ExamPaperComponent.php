<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\ExamPaperComponentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use LogicException;

/**
 * One part of an exam paper's marks, such as Theory out of 80 or Internal assessment out of 20.
 *
 * A part may carry its own pass marks, as classes 11-12 need for theory and practical separately.
 *
 * Components are saved together with their paper by the exam paper actions, which log the change on the paper.
 *
 * @property string $id
 * @property string $school_id
 * @property string $exam_paper_id
 * @property string $name
 * @property int $max_marks
 * @property int|null $pass_marks
 * @property int $sort_order
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read ExamPaper $paper
 */
#[Fillable([
    'exam_paper_id',
    'name',
    'max_marks',
    'pass_marks',
    'sort_order',
])]
class ExamPaperComponent extends Model
{
    /** @use HasFactory<ExamPaperComponentFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * The highest maximum marks one component can carry.
     */
    public const int MAX_MARKS_LIMIT = 1000;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (ExamPaperComponent $component): void {
            if ($component->exists && $component->isDirty('exam_paper_id')) {
                throw new LogicException('A paper component cannot move to another paper.');
            }

            $rawName = $component->getAttributes()['name'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('A paper component name is required.');
            }

            $component->name = trim($rawName);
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
            'max_marks' => 'integer',
            'pass_marks' => 'integer',
            'sort_order' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Get the paper this component belongs to.
     *
     * @return BelongsTo<ExamPaper, $this>
     */
    public function paper(): BelongsTo
    {
        return $this->belongsTo(ExamPaper::class, 'exam_paper_id');
    }

    /**
     * Get the marks entered for this component.
     *
     * @return HasMany<ExamMark, $this>
     */
    public function marks(): HasMany
    {
        return $this->hasMany(ExamMark::class);
    }
}
