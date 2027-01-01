<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\EnrollmentOptionalHead;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RemoveEnrollmentOptionalHead
{
    use AuthorizesLockedFeeActions;

    /**
     * Remove an optional fee head assignment from an enrollment in an open academic year.
     */
    public function handle(User $actor, EnrollmentOptionalHead $enrollmentOptionalHead): void
    {
        $school = CurrentSchool::getOrFail();

        if ($enrollmentOptionalHead->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(EnrollmentOptionalHead::class, [$enrollmentOptionalHead->id]);
        }

        Gate::forUser($actor)->authorize('delete', $enrollmentOptionalHead);

        $enrollmentId = EnrollmentOptionalHead::query()
            ->whereKey($enrollmentOptionalHead->id)
            ->value('enrollment_id');

        if (! is_string($enrollmentId)) {
            throw (new ModelNotFoundException)->setModel(EnrollmentOptionalHead::class, [$enrollmentOptionalHead->id]);
        }

        $academicYearId = Enrollment::query()
            ->whereKey($enrollmentId)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }

        DB::transaction(function () use ($actor, $school, $academicYearId, $enrollmentId, $enrollmentOptionalHead): void {
            $lockedYear = AcademicYear::query()
                ->where('school_id', $school->id)
                ->whereKey($academicYearId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedEnrollment = Enrollment::query()
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($enrollmentId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAssignment = EnrollmentOptionalHead::query()
                ->where('enrollment_id', $lockedEnrollment->id)
                ->whereKey($enrollmentOptionalHead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedAssignment);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot modify optional fee heads in a closed academic year.'),
                ]);
            }

            $snapshot = [
                'enrollment_optional_head_id' => $lockedAssignment->id,
                'enrollment_id' => $lockedEnrollment->id,
                'student_id' => $lockedEnrollment->student_id,
                'academic_year_id' => $lockedYear->id,
                'fee_head_id' => $lockedAssignment->fee_head_id,
                'amount_paise' => $lockedAssignment->amount_paise,
            ];

            $lockedAssignment->delete();

            activity('fee_setup')
                ->causedBy($actor)
                ->performedOn($lockedEnrollment)
                ->withProperties($snapshot)
                ->event('enrollment_optional_head_removed')
                ->log('Optional fee head removed from student');
        }, self::TRANSACTION_ATTEMPTS);
    }
}
