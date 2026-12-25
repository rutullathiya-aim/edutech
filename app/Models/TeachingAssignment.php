<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\TeachingAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * The teacher who teaches one subject to one section, which also decides who may enter that subject's exam marks.
 *
 * @property string $id
 * @property string $school_id
 * @property string $section_id
 * @property string $subject_id
 * @property string $teacher_user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read Section $section
 * @property-read Subject $subject
 * @property-read User $teacher
 */
#[Fillable([
    'section_id',
    'subject_id',
    'teacher_user_id',
])]
class TeachingAssignment extends Model
{
    /** @use HasFactory<TeachingAssignmentFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (TeachingAssignment $assignment): void {
            if ($assignment->exists && ($assignment->isDirty('section_id') || $assignment->isDirty('subject_id'))) {
                throw new LogicException('A teaching assignment cannot move to another section or subject.');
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Configure activity logging options for the teaching assignment.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('teaching_assignment')
            ->logOnly(['section_id', 'subject_id', 'teacher_user_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Build an optimistic-concurrency token for one section's whole set of subject teachers.
     *
     * @param  iterable<TeachingAssignment>  $assignments
     */
    public static function versionTokenFor(iterable $assignments): string
    {
        $entries = [];

        foreach ($assignments as $assignment) {
            $entries[] = [
                $assignment->subject_id,
                $assignment->teacher_user_id,
                $assignment->updated_at?->format('U.u') ?? '',
            ];
        }

        sort($entries);

        return hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR));
    }

    /**
     * Get the section being taught.
     *
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * Get the subject being taught.
     *
     * @return BelongsTo<Subject, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /**
     * Get the teacher who teaches the subject to the section.
     *
     * @return BelongsTo<User, $this>
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_user_id');
    }
}
