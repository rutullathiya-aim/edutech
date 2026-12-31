<?php

namespace App\Models;

use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\SubjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * School-scoped academic subject (scholastic or co-scholastic).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $code
 * @property SubjectKind $kind
 * @property SubjectStatus $status
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 */
#[Fillable([
    'name',
    'code',
    'kind',
])]
class Subject extends Model
{
    /** @use HasFactory<SubjectFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kind' => SubjectKind::Scholastic->value,
        'status' => SubjectStatus::Active->value,
    ];

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Subject $subject): void {
            $attributes = $subject->getAttributes();
            $rawName = $attributes['name'] ?? null;
            $rawKind = $attributes['kind'] ?? null;
            $rawStatus = $attributes['status'] ?? null;

            if (! is_string($rawName) || trim($rawName) === '') {
                throw new InvalidArgumentException('A subject name is required.');
            }

            $subject->name = trim($rawName);

            $rawCode = $attributes['code'] ?? null;

            if (is_string($rawCode)) {
                $trimmedCode = trim($rawCode);
                $subject->code = $trimmedCode !== '' ? $trimmedCode : null;
            }

            if (
                ! $rawKind instanceof SubjectKind
                && (! is_string($rawKind) || SubjectKind::tryFrom($rawKind) === null)
            ) {
                throw new InvalidArgumentException('A valid subject category is required.');
            }

            if (
                ! $rawStatus instanceof SubjectStatus
                && (! is_string($rawStatus) || SubjectStatus::tryFrom($rawStatus) === null)
            ) {
                throw new InvalidArgumentException('A valid subject status is required.');
            }
        });

        static::deleting(function (Subject $subject): void {
            if ($subject->isInactive()) {
                throw new LogicException('An inactive subject cannot be deleted.');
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
            'kind' => SubjectKind::class,
            'status' => SubjectStatus::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Configure activity logging options for the subject.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('subject')
            ->logOnly(['name', 'code', 'kind', 'status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this persisted subject state.
     */
    public function versionToken(): string
    {
        return hash('sha256', json_encode([
            (string) ($this->getKey() ?? ''),
            $this->name,
            $this->code,
            $this->kind->value,
            $this->status->value,
            $this->updated_at?->format('U.u') ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Determine whether the subject is currently active.
     */
    public function isActive(): bool
    {
        return $this->status === SubjectStatus::Active;
    }

    /**
     * Determine whether the subject has been marked inactive.
     */
    public function isInactive(): bool
    {
        return $this->status === SubjectStatus::Inactive;
    }

    /**
     * Scope a query to only include active subjects.
     *
     * @param  Builder<Subject>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', SubjectStatus::Active->value);
    }

    /**
     * Scope a query to order scholastic subjects before co-scholastic subjects alphabetically.
     *
     * @param  Builder<Subject>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderByRaw(
            'CASE WHEN kind = ? THEN 0 ELSE 1 END, name ASC, id ASC',
            [SubjectKind::Scholastic->value],
        );
    }
}
