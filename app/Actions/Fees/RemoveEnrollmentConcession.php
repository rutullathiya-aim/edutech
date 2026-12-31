<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RemoveEnrollmentConcession
{
    use AuthorizesLockedFeeActions;

    /**
     * Remove a concession assignment from an enrollment in an open academic year.
     */
    public function handle(User $actor, EnrollmentConcession $enrollmentConcession): void
    {
        $school = CurrentSchool::getOrFail();

        if ($enrollmentConcession->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(EnrollmentConcession::class, [$enrollmentConcession->id]);
        }

        Gate::forUser($actor)->authorize('delete', $enrollmentConcession);

        $enrollmentId = EnrollmentConcession::query()
            ->whereKey($enrollmentConcession->id)
            ->value('enrollment_id');

        if (! is_string($enrollmentId)) {
            throw (new ModelNotFoundException)->setModel(EnrollmentConcession::class, [$enrollmentConcession->id]);
        }

        $academicYearId = Enrollment::query()
            ->whereKey($enrollmentId)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }

        DB::transaction(function () use ($actor, $school, $academicYearId, $enrollmentId, $enrollmentConcession): void {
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

            $lockedAssignment = EnrollmentConcession::query()
                ->where('enrollment_id', $lockedEnrollment->id)
                ->whereKey($enrollmentConcession->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedAssignment);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot remove concessions in a closed academic year.'),
                ]);
            }

            $snapshot = [
                'enrollment_concession_id' => $lockedAssignment->id,
                'enrollment_id' => $lockedEnrollment->id,
                'student_id' => $lockedEnrollment->student_id,
                'academic_year_id' => $lockedYear->id,
                'concession_type_id' => $lockedAssignment->concession_type_id,
                'reason' => $lockedAssignment->reason,
            ];

            $lockedAssignment->delete();

            activity('fee_concession')
                ->causedBy($actor)
                ->performedOn($lockedEnrollment)
                ->withProperties($snapshot)
                ->event('enrollment_concession_removed')
                ->log('Student concession removed');
        }, self::TRANSACTION_ATTEMPTS);
    }
}
