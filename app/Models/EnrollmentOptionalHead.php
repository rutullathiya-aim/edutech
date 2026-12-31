<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\EnrollmentOptionalHeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Assignment opting an enrollment into an optional fee head (with optional per-instalment amount override).
 *
 * Scoped to its academic year through the immutable Enrollment.academic_year_id via (school_id, enrollment_id).
 *
 * @property string $id
 * @property string $school_id
 * @property string $enrollment_id
 * @property string $fee_head_id
 * @property int|null $amount_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read Enrollment $enrollment
 * @property-read FeeHead $feeHead
 */
#[Fillable([
    'enrollment_id',
    'fee_head_id',
    'amount_paise',
])]
class EnrollmentOptionalHead extends Model
{
    /** @use HasFactory<EnrollmentOptionalHeadFactory> */
    use BelongsToSchool, HasFactory, HasUlids, ScopedBySchool;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
        ];
    }

    /**
     * Get the enrollment this optional fee head is assigned to.
     *
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Get the optional fee head.
     *
     * @return BelongsTo<FeeHead, $this>
     */
    public function feeHead(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class);
    }
}
