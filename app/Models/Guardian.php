<?php

namespace App\Models;

use App\Casts\NormalizedEmail;
use App\Casts\NormalizedMobile;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\GuardianFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $user_id
 * @property string $name
 * @property string|null $mobile
 * @property string|null $email
 * @property string|null $occupation
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read User|null $user
 */
#[Fillable([
    'name',
    'mobile',
    'email',
    'occupation',
])]
class Guardian extends Model
{
    /** @use HasFactory<GuardianFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Guardian $guardian): void {
            $rawName = $guardian->getAttribute('name');
            if (is_string($rawName)) {
                $guardian->name = trim($rawName);
            }

            $rawOccupation = $guardian->getAttribute('occupation');
            if (is_string($rawOccupation)) {
                $trimmedOccupation = trim($rawOccupation);
                $guardian->occupation = $trimmedOccupation !== '' ? $trimmedOccupation : null;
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
            'mobile' => NormalizedMobile::class,
            'email' => NormalizedEmail::class,
        ];
    }

    /**
     * Configure activity logging options for the guardian.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('guardian')
            ->logOnly(['name', 'mobile', 'email', 'occupation'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the user account linked to this guardian profile, if claimed.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get all invitations associated with this guardian profile.
     *
     * @return HasMany<Invitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    /**
     * Get all student-guardian links for this guardian.
     *
     * @return HasMany<StudentGuardian, $this>
     */
    public function studentGuardians(): HasMany
    {
        return $this->hasMany(StudentGuardian::class);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this guardian's directory record.
     */
    public function versionToken(): string
    {
        return hash('sha256', implode('|', [
            (string) ($this->getKey() ?? ''),
            (string) $this->school_id,
            $this->name,
            $this->mobile ?? '',
            $this->email ?? '',
            $this->occupation ?? '',
            $this->updated_at?->format('U.u') ?? '',
        ]));
    }

    /**
     * Get all students linked to this guardian.
     *
     * Read-only: never call attach() or sync(), which bypass ULID, school_id, audit logging, and primary-guardian guards. Use StudentGuardian actions instead.
     *
     * @return BelongsToMany<Student, $this>
     */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'student_guardian')
            ->withPivot(['id', 'school_id', 'relationship', 'is_primary'])
            ->withTimestamps();
    }
}
