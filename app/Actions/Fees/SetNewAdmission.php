<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SetNewAdmission
{
    use AuthorizesLockedFeeActions;

    public function __construct(private GenerateFeeCharges $generateFeeCharges) {}

    /**
     * Record whether an enrollment is a new admission, then bring its charges in line with the fee structure.
     *
     * Only new admissions are billed the fee heads meant for new admissions, such as the admission fee, so
     * correcting the flag adds or cancels those unpaid charges. Returns null when the class has no fee structure.
     */
    public function handle(User $actor, Enrollment $enrollment, bool $isNewAdmission): ?GenerateFeeChargesResult
    {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        Gate::forUser($actor)->authorize('create', FeeCharge::class);

        $updated = DB::transaction(function () use ($actor, $school, $enrollment, $isNewAdmission): Enrollment {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($enrollment->academic_year_id)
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
                    'academic_year_id' => __('Cannot change fees in a closed academic year.'),
                ]);
            }

            if ($lockedEnrollment->is_new_admission === $isNewAdmission) {
                return $lockedEnrollment;
            }

            $lockedEnrollment->is_new_admission = $isNewAdmission;
            $lockedEnrollment->save();

            activity('fee_charge')
                ->causedBy($actor)
                ->performedOn($lockedEnrollment)
                ->event('new_admission_changed')
                ->withProperties([
                    'enrollment_id' => $lockedEnrollment->id,
                    'student_id' => $lockedEnrollment->student_id,
                    'academic_year_id' => $lockedYear->id,
                    'is_new_admission' => $isNewAdmission,
                ])
                ->log($isNewAdmission ? 'Marked as a new admission' : 'Marked as a continuing student');

            return $lockedEnrollment;
        }, self::TRANSACTION_ATTEMPTS);

        return $this->generateFeeCharges->syncEnrollment($actor, $updated);
    }
}
