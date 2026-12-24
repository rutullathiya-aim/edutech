<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\ReapplyConcessionsResult;
use App\Enums\FeeChargeKind;
use App\Models\AcademicYear;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\FeeCharge;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ReapplyConcessions
{
    use AuthorizesLockedFeeActions;

    /**
     * Recalculate concession_paise on unpaid structure charges for an enrollment, leaving paid charges untouched.
     */
    public function handle(User $actor, Enrollment $enrollment): ReapplyConcessionsResult
    {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $academicYearId = Enrollment::query()
            ->whereKey($enrollment->id)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        return DB::transaction(function () use ($actor, $school, $academicYearId, $enrollment): ReapplyConcessionsResult {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYearId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedEnrollment = Enrollment::query()
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', FeeCharge::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot reapply concessions in a closed academic year.'),
                ]);
            }

            /** @var Collection<int, EnrollmentConcession> $assignments */
            $assignments = EnrollmentConcession::query()
                ->where('enrollment_id', $lockedEnrollment->id)
                ->with('concessionType')
                ->lockForUpdate()
                ->get();

            /** @var list<ConcessionType> $concessionTypes */
            $concessionTypes = [];

            foreach ($assignments as $assignment) {
                $concessionTypes[] = $assignment->concessionType;
            }

            /** @var Collection<int, FeeCharge> $charges */
            $charges = FeeCharge::query()
                ->where('enrollment_id', $lockedEnrollment->id)
                ->where('kind', FeeChargeKind::Structure)
                ->whereNull('cancelled_at')
                ->with(['feeHead', 'installment'])
                ->lockForUpdate()
                ->get();

            $updatedCount = 0;
            $oldTotal = 0;
            $newTotal = 0;

            /** @var list<array{
             *     fee_charge_id: string,
             *     fee_head_name: string,
             *     installment_name: string|null,
             *     amount_paise: int,
             *     paid_paise: int,
             *     current_concession_paise: int,
             *     computed_concession_paise: int,
             * }> $skippedPaidCharges
             */
            $skippedPaidCharges = [];

            foreach ($charges as $charge) {
                $computedConcession = ConcessionType::totalDiscountForCharge(
                    $concessionTypes,
                    $charge->amount_paise,
                    $charge->fee_head_id,
                );

                if ($charge->paid_paise > 0) {
                    $skippedPaidCharges[] = [
                        'fee_charge_id' => $charge->id,
                        'fee_head_name' => $charge->feeHead->name,
                        'installment_name' => $charge->installment?->name,
                        'amount_paise' => $charge->amount_paise,
                        'paid_paise' => $charge->paid_paise,
                        'current_concession_paise' => $charge->concession_paise,
                        'computed_concession_paise' => $computedConcession,
                    ];

                    continue;
                }

                $oldTotal += $charge->concession_paise;
                $newTotal += $computedConcession;

                if ($charge->concession_paise !== $computedConcession) {
                    $charge->concession_paise = $computedConcession;
                    $charge->save();
                    $updatedCount++;
                }
            }

            if ($updatedCount > 0) {
                activity('fee_concession')
                    ->causedBy($actor)
                    ->performedOn($lockedEnrollment)
                    ->event('concessions_reapplied')
                    ->withProperties([
                        'enrollment_id' => $lockedEnrollment->id,
                        'student_id' => $lockedEnrollment->student_id,
                        'academic_year_id' => $lockedYear->id,
                        'charges_updated' => $updatedCount,
                        'charges_skipped_paid' => count($skippedPaidCharges),
                        'old_concession_total_paise' => $oldTotal,
                        'new_concession_total_paise' => $newTotal,
                    ])
                    ->log('Concessions reapplied to unpaid charges');
            }

            return new ReapplyConcessionsResult(
                chargesUpdated: $updatedCount,
                chargesSkippedPaid: count($skippedPaidCharges),
                oldConcessionTotalPaise: $oldTotal,
                newConcessionTotalPaise: $newTotal,
                skippedPaidCharges: $skippedPaidCharges,
            );
        }, self::TRANSACTION_ATTEMPTS);
    }
}
