<?php

namespace App\Actions\Students;

use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Data\MarkStudentLeftResult;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class MarkStudentLeft
{
    use InteractsWithStudentRecords;

    /**
     * Mark an enrollment as left from a given date and immediately sync unpaid fee charges when permitted.
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        CarbonInterface|string $leftOn,
        ?GenerateFeeCharges $generateFeeCharges = null,
    ): MarkStudentLeftResult {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        $rawLeftOn = $leftOn instanceof CarbonInterface ? $leftOn->toDateString() : trim($leftOn);

        Validator::make(
            ['left_on' => $rawLeftOn],
            ['left_on' => ['bail', 'required', 'date_format:Y-m-d']],
            [
                'left_on.required' => __('Please enter the student leaving date.'),
                'left_on.date_format' => __('Leaving date must be in YYYY-MM-DD format.'),
            ],
        )->validate();

        $parsedLeftOn = CarbonImmutable::createFromFormat('!Y-m-d', $rawLeftOn);

        if (! $parsedLeftOn instanceof CarbonImmutable || $parsedLeftOn->toDateString() !== $rawLeftOn) {
            throw ValidationException::withMessages([
                'left_on' => __('Please enter a valid calendar leaving date.'),
            ]);
        }

        $student = Student::query()->findOrFail($enrollment->student_id);
        Gate::forUser($actor)->authorize('update', $student);

        /** @var array{enrollment: Enrollment, year: AcademicYear} $updated */
        $updated = DB::transaction(function () use ($actor, $school, $enrollment, $student, $parsedLeftOn, $rawLeftOn): array {
            $lockedSchool = $this->lockSchool($school->id);
            $this->ensureActiveMember($actor, $lockedSchool->id);

            $lockedYear = AcademicYear::query()
                ->where('school_id', $lockedSchool->id)
                ->whereKey($enrollment->academic_year_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedStudent = $this->lockAndAuthorizeStudent($actor, $student);

            $lockedEnrollment = Enrollment::query()
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($enrollment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot mark a student as left in a closed academic year.'),
                ]);
            }

            if ($parsedLeftOn->lessThan($lockedEnrollment->enrolled_on->startOfDay())) {
                throw ValidationException::withMessages([
                    'left_on' => __('Leaving date cannot be before enrollment date (:enrolled).', [
                        'enrolled' => $lockedEnrollment->enrolled_on->format('d/m/Y'),
                    ]),
                ]);
            }

            if ($parsedLeftOn->greaterThan($lockedYear->ends_on->startOfDay())) {
                throw ValidationException::withMessages([
                    'left_on' => __('Leaving date cannot fall after the academic year end (:end).', [
                        'end' => $lockedYear->ends_on->format('d/m/Y'),
                    ]),
                ]);
            }

            $lockedEnrollment->status = EnrollmentStatus::Left;
            $lockedEnrollment->left_on = $parsedLeftOn;
            $lockedEnrollment->save();

            $hasOtherActiveEnrollments = Enrollment::query()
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
                ->event('student_marked_left')
                ->withProperties([
                    'student_id' => $lockedStudent->id,
                    'enrollment_id' => $lockedEnrollment->id,
                    'academic_year_id' => $lockedYear->id,
                    'left_on' => $rawLeftOn,
                ])
                ->log('Student marked as left');

            return [
                'enrollment' => $lockedEnrollment->refresh(),
                'year' => $lockedYear,
            ];
        }, self::TRANSACTION_ATTEMPTS);

        $actor->unsetRelation('roles')->unsetRelation('permissions');

        if (! Gate::forUser($actor)->allows('create', FeeCharge::class)) {
            return new MarkStudentLeftResult(
                enrollment: $updated['enrollment'],
                feeSynced: false,
                feeSyncSkipped: true,
            );
        }

        try {
            $syncAction = $generateFeeCharges ?? app(GenerateFeeCharges::class);
            $syncResult = $syncAction->handle($actor, $updated['year'], enrollment: $updated['enrollment']);
        } catch (Throwable $exception) {
            report($exception);

            return new MarkStudentLeftResult(
                enrollment: $updated['enrollment'],
                feeSynced: false,
                feeSyncSkipped: false,
                feeSyncError: $exception->getMessage(),
            );
        }

        return new MarkStudentLeftResult(
            enrollment: $updated['enrollment'],
            feeSynced: true,
            feeSyncResult: $syncResult,
        );
    }
}
