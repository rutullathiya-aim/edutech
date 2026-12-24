<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\EnrollmentConcessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Approved discount assignment linking a ConcessionType onto one academic-year enrollment.
 *
 * Scoped to its academic year through the immutable Enrollment.academic_year_id via (school_id, enrollment_id).
 *
 * @property string $id
 * @property string $school_id
 * @property string $enrollment_id
 * @property string $concession_type_id
 * @property string $reason
 * @property string $approved_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read Enrollment $enrollment
 * @property-read ConcessionType $concessionType
 * @property-read User $approvedBy
 */
#[Fillable([
    'enrollment_id',
    'concession_type_id',
    'reason',
    'approved_by',
])]
class EnrollmentConcession extends Model
{
    /** @use HasFactory<EnrollmentConcessionFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * Get the enrollment this concession applies to.
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Get the concession rule definition.
     *
     * @return BelongsTo<ConcessionType, $this>
     */
    public function concessionType(): BelongsTo
    {
        return $this->belongsTo(ConcessionType::class);
    }

    /**
     * Get the staff member who approved this concession.
     *
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
