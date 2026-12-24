<?php

namespace App\Actions\Fees;

use App\Actions\Fees\Concerns\AuthorizesLockedFeeActions;
use App\Actions\Students\Import\StudentImportColumns;
use App\Models\AcademicYear;
use App\Models\ConcessionType;
use App\Models\Enrollment;
use App\Models\EnrollmentConcession;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AssignEnrollmentConcession
{
    use AuthorizesLockedFeeActions;

    /**
     * Assign an active concession type to an enrollment inside a year-first locked transaction.
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        ConcessionType $concessionType,
        string $reason,
    ): EnrollmentConcession {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        if ($concessionType->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(ConcessionType::class, [$concessionType->id]);
        }

        Gate::forUser($actor)->authorize('create', EnrollmentConcession::class);

        $trimmedReason = trim($reason);

        Validator::make(
            ['reason' => $trimmedReason],
            ['reason' => ['bail', 'required', 'string', 'max:150']],
            [
                'reason.required' => __('Please enter a reason or approval note for this concession.'),
                'reason.max' => __('Concession reason may not exceed 150 characters.'),
            ],
        )->validate();

        if (StudentImportColumns::startsWithDisallowedFormulaCharacter($trimmedReason)) {
            throw ValidationException::withMessages([
                'reason' => __('Concession reason cannot start with = or @.'),
            ]);
        }

        $academicYearId = Enrollment::query()
            ->whereKey($enrollment->id)
            ->value('academic_year_id');

        if (! is_string($academicYearId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        return DB::transaction(function () use ($actor, $school, $academicYearId, $enrollment, $concessionType, $trimmedReason): EnrollmentConcession {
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

            $lockedType = ConcessionType::query()
                ->whereKey($concessionType->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'create', EnrollmentConcession::class);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot assign concessions in a closed academic year.'),
                ]);
            }

            if (! $lockedType->is_active) {
                throw ValidationException::withMessages([
                    'concession_type_id' => __('Inactive concession types cannot be assigned.'),
                ]);
            }

            $alreadyAssigned = EnrollmentConcession::query()
                ->where('enrollment_id', $lockedEnrollment->id)
                ->where('concession_type_id', $lockedType->id)
                ->exists();

            if ($alreadyAssigned) {
                throw ValidationException::withMessages([
                    'concession_type_id' => __('This concession is already assigned to the student for this year.'),
                ]);
            }

            $assignment = EnrollmentConcession::create([
                'enrollment_id' => $lockedEnrollment->id,
                'concession_type_id' => $lockedType->id,
                'reason' => $trimmedReason,
                'approved_by' => $actor->id,
            ]);

            activity('fee_concession')
                ->causedBy($actor)
                ->performedOn($assignment)
                ->event('enrollment_concession_assigned')
                ->withProperties([
                    'enrollment_id' => $lockedEnrollment->id,
                    'student_id' => $lockedEnrollment->student_id,
                    'academic_year_id' => $lockedYear->id,
                    'concession_type_id' => $lockedType->id,
                    'concession_name' => $lockedType->name,
                    'reason' => $trimmedReason,
                ])
                ->log('Student concession assigned');

            return $assignment;
        }, self::TRANSACTION_ATTEMPTS);
    }
}
