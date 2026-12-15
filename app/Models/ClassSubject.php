<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\ClassSubjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Curriculum assignment linking a subject to a school class.
 *
 * @property string $id
 * @property string $school_id
 * @property string $class_id
 * @property string $subject_id
 * @property bool $is_optional
 * @property int $sort_order
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read SchoolClass $schoolClass
 * @property-read Subject $subject
 */
#[Fillable([
    'class_id',
    'subject_id',
    'is_optional',
    'sort_order',
])]
class ClassSubject extends Model
{
    /** @use HasFactory<ClassSubjectFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_optional' => false,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (ClassSubject $classSubject): void {
            if ((! $classSubject->exists || $classSubject->isDirty('class_id')) && $classSubject->resolveParentModel(SchoolClass::class, $classSubject->class_id)?->isInactive()) {
                throw new LogicException('Cannot assign subjects to an inactive class.');
            }

            if ((! $classSubject->exists || $classSubject->isDirty('subject_id')) && $classSubject->resolveParentModel(Subject::class, $classSubject->subject_id)?->isArchived()) {
                throw new LogicException('Cannot assign an archived subject to a class.');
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
            'is_optional' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Configure activity logging options for the class subject.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('class_subject')
            ->logOnly(['class_id', 'subject_id', 'is_optional', 'sort_order'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the class this curriculum entry belongs to.
     *
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * Get the subject this curriculum entry points to.
     *
     * @return BelongsTo<Subject, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }
}
