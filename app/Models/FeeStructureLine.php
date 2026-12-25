<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\ScopedBySchool;
use Carbon\CarbonImmutable;
use Database\Factories\FeeStructureLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Positive fee amount configured for a class, fee head, and instalment within an academic year.
 *
 * Zero-amount cells are omitted rather than stored, and SaveFeeStructure writes one summary audit entry.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $class_id
 * @property string $fee_head_id
 * @property string $fee_installment_id
 * @property int $amount_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read School $school
 * @property-read AcademicYear $academicYear
 * @property-read SchoolClass $schoolClass
 * @property-read FeeHead $feeHead
 * @property-read FeeInstallment $installment
 */
#[Fillable([
    'academic_year_id',
    'class_id',
    'fee_head_id',
    'fee_installment_id',
    'amount_paise',
])]
class FeeStructureLine extends Model
{
    /** @use HasFactory<FeeStructureLineFactory> */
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
     * Get the academic year for this structure line.
     *
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the class for this structure line.
     *
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * Get the fee head for this structure line.
     *
     * @return BelongsTo<FeeHead, $this>
     */
    public function feeHead(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class);
    }

    /**
     * Get the billing instalment for this structure line.
     *
     * @return BelongsTo<FeeInstallment, $this>
     */
    public function installment(): BelongsTo
    {
        return $this->belongsTo(FeeInstallment::class, 'fee_installment_id');
    }

    /**
     * Build an optimistic-concurrency version token for one class grid from its persisted lines.
     *
     * @param  iterable<FeeStructureLine>  $lines
     */
    public static function gridVersionToken(iterable $lines): string
    {
        $entries = [];

        foreach ($lines as $line) {
            $entries[] = [
                $line->fee_head_id,
                $line->fee_installment_id,
                $line->amount_paise,
                $line->updated_at?->format('U.u') ?? '',
            ];
        }

        sort($entries);

        return hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR));
    }
}
