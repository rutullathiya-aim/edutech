<?php

namespace App\Actions\Students;

use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Data\MarkStudentLeftResult;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeSyncOutcome;
use App\Enums\LeavingReason;
use App\Enums\StudentStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MarkStudentLeft
{
    use InteractsWithStudentRecords;

    /**
     * Mark an enrollment as left from a given date with the reason, then bring the student's fee charges up to date.
     *
     * Unpaid charges for instalments falling due after the leaving date are cancelled as part of leaving,
     * so no fee permission is needed for that.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Student|AcademicYear|Enrollment>
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        CarbonInterface|string $leftOn,
        ?GenerateFeeCharges $generateFeeCharges = null,
        LeavingReason|string|null $reason = null,
        ?string $remarks = null,
    ): MarkStudentLeftResult {
        return $this->endEnrollment($actor, $enrollment, $leftOn, $reason, $remarks, $generateFeeCharges, withdrawal: false);
    }

    /**
     * Withdraw a student's admission from the given date, then bring the student's fee charges up to date.
     *
     * A withdrawn admission owes nothing more: every unpaid charge is cancelled, whatever its due date, and
     * amounts already paid are kept so a refund can be recorded under the school's refund policy.
     */
    public function withdrawAdmission(
        User $actor,
        Enrollment $enrollment,
        CarbonInterface|string $withdrawnOn,
        ?string $remarks = null,
        ?GenerateFeeCharges $generateFeeCharges = null,
    ): MarkStudentLeftResult {
        return $this->endEnrollment($actor, $enrollment, $withdrawnOn, LeavingReason::AdmissionWithdrawn, $remarks, $generateFeeCharges, withdrawal: true);
    }

    /**
     * End an active enrollment on a checked date with a reason, mark the student left when nothing else is active, and sync fees.
     */
    private function endEnrollment(
        User $actor,
        Enrollment $enrollment,
        CarbonInterface|string $leftOn,
        LeavingReason|string|null $reason,
        ?string $remarks,
        ?GenerateFeeCharges $generateFeeCharges,
        bool $withdrawal,
    ): MarkStudentLeftResult {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        $student = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->whereKey($enrollment->student_id)
            ->firstOrFail();

        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        $dateNoun = $withdrawal ? __('withdrawal date') : __('leaving date');

        $rawLeftOn = $leftOn instanceof CarbonInterface ? $leftOn->toDateString() : trim($leftOn);

        Validator::make(
            ['left_on' => $rawLeftOn],
            ['left_on' => ['bail', 'required', 'date_format:Y-m-d']],
            [
                'left_on.required' => __('Please enter the :date.', ['date' => $dateNoun]),
                'left_on.date_format' => __('The :date must be in YYYY-MM-DD format.', ['date' => $dateNoun]),
            ],
        )->validate();

        $parsedLeftOn = CarbonImmutable::createFromFormat('!Y-m-d', $rawLeftOn);

        if (! $parsedLeftOn instanceof CarbonImmutable || $parsedLeftOn->toDateString() !== $rawLeftOn) {
            throw ValidationException::withMessages([
                'left_on' => __('Please enter a valid calendar :date.', ['date' => $dateNoun]),
            ]);
        }

        if ($parsedLeftOn->greaterThan($school->today())) {
            throw ValidationException::withMessages([
                'left_on' => __('The :date cannot be in the future. Record it on or after the day it happened.', ['date' => $dateNoun]),
            ]);
        }

        [$leavingReason, $leavingRemarks] = $withdrawal
            ? [LeavingReason::AdmissionWithdrawn, $this->validateRemarks($remarks, required: false)]
            : $this->validateLeavingReason($reason, $remarks);

        /** @var array{enrollment: Enrollment, year: AcademicYear} $updated */
        $updated = $this->transactionWithBackoff(function () use ($actor, $school, $enrollment, $student, $parsedLeftOn, $rawLeftOn, $leavingReason, $leavingRemarks, $withdrawal, $dateNoun): array {
            $lockedSchool = $this->lockSchool($school->id);

            $lockedYear = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereKey($enrollment->academic_year_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedStudent = $this->lockAndAuthorizeStudent($actor, $lockedSchool->id, $student);

            $lockedEnrollment = Enrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => $withdrawal
                        ? __('Cannot withdraw an admission in a closed academic year.')
                        : __('Cannot mark a student as left in a closed academic year.'),
                ]);
            }

            if (! $lockedEnrollment->isActive()) {
                throw ValidationException::withMessages([
                    'enrollment' => __('This enrollment is no longer active. Reload the page to see its current status.'),
                ]);
            }

            if ($withdrawal && ! $lockedEnrollment->is_new_admission) {
                throw ValidationException::withMessages([
                    'enrollment' => __('Only a new admission can be withdrawn. Mark a continuing student as left instead.'),
                ]);
            }

            if ($parsedLeftOn->lessThan($lockedEnrollment->enrolled_on->startOfDay())) {
                throw ValidationException::withMessages([
                    'left_on' => __('The :date cannot be before the enrollment date (:enrolled).', [
                        'date' => $dateNoun,
                        'enrolled' => $lockedEnrollment->enrolled_on->format('d/m/Y'),
                    ]),
                ]);
            }

            if ($parsedLeftOn->greaterThan($lockedYear->ends_on->startOfDay())) {
                throw ValidationException::withMessages([
                    'left_on' => __('The :date cannot fall after the academic year end (:end).', [
                        'date' => $dateNoun,
                        'end' => $lockedYear->ends_on->format('d/m/Y'),
                    ]),
                ]);
            }

            $lockedEnrollment->status = EnrollmentStatus::Left;
            $lockedEnrollment->left_on = $parsedLeftOn;
            $lockedEnrollment->leaving_reason = $leavingReason;
            $lockedEnrollment->leaving_remarks = $leavingRemarks;
            $lockedEnrollment->save();

            $hasOtherActiveEnrollments = Enrollment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->where('student_id', $lockedStudent->id)
                ->where('id', '!=', $lockedEnrollment->id)
                ->where('status', EnrollmentStatus::Active)
                ->exists();

            if (! $hasOtherActiveEnrollments) {
                $lockedStudent->status = StudentStatus::Left;
                $lockedStudent->save();
            }

            activity('student')
                ->causedBy($actor)
                ->performedOn($lockedEnrollment)
                ->event($withdrawal ? 'admission_withdrawn' : 'student_marked_left')
                ->withProperties([
                    'student_id' => $lockedStudent->id,
                    'enrollment_id' => $lockedEnrollment->id,
                    'academic_year_id' => $lockedYear->id,
                    'left_on' => $rawLeftOn,
                    'leaving_reason' => $leavingReason->value,
                    'leaving_remarks' => $leavingRemarks,
                ])
                ->log($withdrawal ? 'Admission withdrawn' : 'Student marked as left');

            return [
                'enrollment' => $lockedEnrollment->refresh(),
                'year' => $lockedYear,
            ];
        });

        $feeSync = $this->syncEnrollmentFees($actor, $updated['enrollment'], $generateFeeCharges);

        return new MarkStudentLeftResult(
            enrollment: $updated['enrollment'],
            feeSynced: $feeSync->synced(),
            feeSyncResult: $feeSync->result,
            feeSyncSkipped: $feeSync->outcome === FeeSyncOutcome::NotSetUp,
            feeSyncFailed: $feeSync->outcome === FeeSyncOutcome::Failed,
        );
    }

    /**
     * Validate the leaving reason and remarks, which the admission-withdrawal register and the transfer certificate need.
     *
     * @return array{0: LeavingReason, 1: string|null}
     *
     * @throws ValidationException
     */
    private function validateLeavingReason(LeavingReason|string|null $reason, ?string $remarks): array
    {
        $leavingReason = is_string($reason) ? LeavingReason::tryFrom(trim($reason)) : $reason;

        if (! $leavingReason instanceof LeavingReason || $leavingReason === LeavingReason::AdmissionWithdrawn) {
            throw ValidationException::withMessages([
                'leaving_reason' => __('Choose why the student is leaving.'),
            ]);
        }

        return [$leavingReason, $this->validateRemarks($remarks, required: $leavingReason->requiresRemarks())];
    }

    /**
     * Validate the optional leaving or withdrawal remarks, which appear on registers and certificates.
     *
     * @throws ValidationException
     */
    private function validateRemarks(?string $remarks, bool $required): ?string
    {
        $trimmedRemarks = $remarks !== null ? trim($remarks) : '';

        if ($required && $trimmedRemarks === '') {
            throw ValidationException::withMessages([
                'leaving_remarks' => __('Add a short remark for this leaving reason.'),
            ]);
        }

        if (mb_strlen($trimmedRemarks) > 255) {
            throw ValidationException::withMessages([
                'leaving_remarks' => __('Remarks may not exceed 255 characters.'),
            ]);
        }

        if (Spreadsheet::startsWithDisallowedFormulaCharacter($trimmedRemarks)) {
            throw ValidationException::withMessages([
                'leaving_remarks' => __('Remarks cannot start with = or @.'),
            ]);
        }

        return $trimmedRemarks !== '' ? $trimmedRemarks : null;
    }
}
