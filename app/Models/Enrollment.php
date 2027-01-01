<?php

namespace App\Models;

use App\Enums\EnrollmentStatus;
use App\Enums\LeavingReason;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\EnrollmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $academic_year_id
 * @property string $section_id
 * @property int|null $roll_number
 * @property EnrollmentStatus $status
 * @property CarbonImmutable $enrolled_on
 * @property bool $is_new_admission
 * @property CarbonImmutable|null $left_on
 * @property LeavingReason|null $leaving_reason
 * @property string|null $leaving_remarks
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read Student $student
 * @property-read AcademicYear $academicYear
 * @property-read Section $section
 */
#[Fillable([
    'student_id',
    'academic_year_id',
    'section_id',
    'roll_number',
    'status',
    'enrolled_on',
    'is_new_admission',
    'left_on',
    'leaving_reason',
    'leaving_remarks',
])]
class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
    use BelongsToSchool, HasFactory, HasUlids, LogsActivity, ScopedBySchool;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => EnrollmentStatus::Active,
        'is_new_admission' => false,
    ];

    /**
     * How long before the session starts an admission still counts as a new admission for that session.
     *
     * Admissions for an April session usually open in October to December of the year before.
     */
    public const int NEW_ADMISSION_LEAD_MONTHS = 6;

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Enrollment $enrollment): void {
            if ($enrollment->exists && ($enrollment->isDirty('student_id') || $enrollment->isDirty('academic_year_id'))) {
                throw new LogicException('Cannot change the student or academic year of an existing enrollment.');
            }

            if ($enrollment->resolveParentModel(AcademicYear::class, $enrollment->academic_year_id)?->isClosed()) {
                throw new LogicException('Cannot create or modify an enrollment in a closed academic year.');
            }

            if (! $enrollment->exists || $enrollment->isDirty('section_id')) {
                $section = $enrollment->resolveParentModel(Section::class, $enrollment->section_id);
                $schoolClass = $section !== null
                    ? $enrollment->resolveParentModel(SchoolClass::class, $section->class_id)
                    : null;

                if ($schoolClass?->isInactive()) {
                    throw new LogicException('Cannot enroll a student in a section belonging to an inactive class.');
                }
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
            'roll_number' => 'integer',
            'status' => EnrollmentStatus::class,
            'enrolled_on' => 'date',
            'is_new_admission' => 'boolean',
            'left_on' => 'date',
            'leaving_reason' => LeavingReason::class,
        ];
    }

    /**
     * Suggest whether a student admitted on the given date is a new admission for the given academic year.
     *
     * New admissions pay one-time heads such as the admission fee. A student counts as new when their
     * admission date falls in the session or in the months before it when admissions for it were open;
     * an older admission date means a continuing student, for example one entered at go-live.
     */
    public static function suggestsNewAdmission(CarbonImmutable $admissionDate, AcademicYear $academicYear): bool
    {
        return $admissionDate->startOfDay()->greaterThanOrEqualTo(
            $academicYear->starts_on->startOfDay()->subMonthsNoOverflow(self::NEW_ADMISSION_LEAD_MONTHS),
        );
    }

    /**
     * Configure activity logging options for the enrollment.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('enrollment')
            ->logOnly(['student_id', 'academic_year_id', 'section_id', 'roll_number', 'status', 'enrolled_on', 'is_new_admission', 'left_on', 'leaving_reason', 'leaving_remarks'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the student for this enrollment.
     *
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * Get the academic year for this enrollment.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the section for this enrollment.
     *
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * Get all attendance records recorded for this enrollment.
     *
     * @return HasMany<AttendanceRecord, $this>
     */
    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    /**
     * Get all concessions assigned to this enrollment.
     *
     * @return HasMany<EnrollmentConcession, $this>
     */
    public function concessions(): HasMany
    {
        return $this->hasMany(EnrollmentConcession::class);
    }

    /**
     * Get all optional fee heads assigned to this enrollment.
     *
     * @return HasMany<EnrollmentOptionalHead, $this>
     */
    public function optionalHeads(): HasMany
    {
        return $this->hasMany(EnrollmentOptionalHead::class);
    }

    /**
     * Get all fee charges generated or added for this enrollment.
     *
     * @return HasMany<FeeCharge, $this>
     */
    public function feeCharges(): HasMany
    {
        return $this->hasMany(FeeCharge::class);
    }

    /**
     * Get all fee receipts collected for this enrollment.
     *
     * @return HasMany<FeeReceipt, $this>
     */
    public function feeReceipts(): HasMany
    {
        return $this->hasMany(FeeReceipt::class);
    }

    /**
     * Get all fee refund vouchers paid back to this enrollment.
     *
     * @return HasMany<FeeRefund, $this>
     */
    public function feeRefunds(): HasMany
    {
        return $this->hasMany(FeeRefund::class);
    }

    /**
     * Build a deterministic optimistic-concurrency version token for this enrollment's placement.
     */
    public function versionToken(): string
    {
        return hash('sha256', implode('|', [
            (string) ($this->getKey() ?? ''),
            (string) $this->school_id,
            $this->section_id,
            (string) ($this->roll_number ?? ''),
            $this->status->value,
            $this->updated_at?->format('U.u') ?? '',
        ]));
    }

    /**
     * Sort key placing the current academic year first, then newer years, for picking a student's latest enrollment.
     *
     * Requires the academicYear relation with is_current and starts_on loaded.
     */
    public function recencySortKey(): string
    {
        return ($this->academicYear->is_current ? '1' : '0').$this->academicYear->starts_on->format('Y-m-d');
    }

    /**
     * Determine whether this enrollment is active.
     */
    public function isActive(): bool
    {
        return $this->status === EnrollmentStatus::Active;
    }

    /**
     * Scope a query to only include active enrollments.
     *
     * @param  Builder<Enrollment>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', EnrollmentStatus::Active);
    }
}
