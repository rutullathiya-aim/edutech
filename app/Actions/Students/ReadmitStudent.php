<?php

namespace App\Actions\Students;

use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Concerns\ValidatesStudentPayload;
use App\Actions\Students\Data\ReadmitStudentResult;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReadmitStudent
{
    use InteractsWithStudentRecords, ValidatesStudentPayload;

    /**
     * Re-admit a former student into a later academic year with a new enrollment, then bill it from the fee structure.
     *
     * The student keeps their permanent record and admission number. `is_new_admission` (default true) bills one-time heads such as the admission fee again.
     *
     * @param  array<string, mixed>  $placement  academic_year_id, class_id, section_id, roll_number, enrolled_on, is_new_admission
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Student|AcademicYear|Enrollment|Section|SchoolClass>
     * @throws ValidationException
     */
    public function handle(User $actor, Student $student, array $placement, ?GenerateFeeCharges $generateFeeCharges = null): ReadmitStudentResult
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureStudentBelongsToSchool($student, $school->id);
        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        $normalized = $this->normalizeEnrollmentInput($placement);
        $normalized['is_new_admission'] = $placement['is_new_admission'] ?? true;

        try {
            $enrollment = $this->transactionWithBackoff(function () use ($actor, $student, $school, $normalized): Enrollment {
                $lockedSchool = $this->lockSchool($school->id);
                $lockedStudent = $this->lockAndAuthorizeStudent($actor, $lockedSchool->id, $student);

                $this->ensureFormerStudent($lockedSchool->id, $lockedStudent);

                $validated = Validator::make(
                    $normalized,
                    $this->enrollmentPlacementRules(
                        $lockedSchool->id,
                        $normalized['academic_year_id'],
                        $normalized['section_id'],
                        $normalized['class_id'],
                    ),
                    ['enrolled_on.required' => __('Enter the date the student re-joins.')],
                )->validate();

                $academicYearId = (string) $validated['academic_year_id'];
                $enrolledOn = CarbonImmutable::parse((string) $validated['enrolled_on'])->startOfDay();

                $alreadyEnrolled = Enrollment::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->where('student_id', $lockedStudent->id)
                    ->where('academic_year_id', $academicYearId)
                    ->exists();

                if ($alreadyEnrolled) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => __('The student already has an enrollment in this academic year. Reinstate it instead.'),
                    ]);
                }

                $lastLeftOn = Enrollment::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->where('student_id', $lockedStudent->id)
                    ->whereNotNull('left_on')
                    ->orderByDesc('left_on')
                    ->first(['id', 'school_id', 'left_on'])
                    ?->left_on;

                if ($lastLeftOn !== null && ! $enrolledOn->greaterThan($lastLeftOn->startOfDay())) {
                    throw ValidationException::withMessages([
                        'enrolled_on' => __('The re-joining date must be after the student left on :date.', [
                            'date' => $lastLeftOn->format('d/m/Y'),
                        ]),
                    ]);
                }

                $section = $this->lockAndVerifyEnrollableSection(
                    $lockedSchool->id,
                    $academicYearId,
                    (string) $validated['section_id'],
                    $enrolledOn,
                );

                $created = Enrollment::create([
                    'student_id' => $lockedStudent->id,
                    'academic_year_id' => $section->academic_year_id,
                    'section_id' => $section->id,
                    'roll_number' => $validated['roll_number'] ?? null,
                    'status' => EnrollmentStatus::Active,
                    'enrolled_on' => $enrolledOn->toDateString(),
                    'is_new_admission' => filter_var($validated['is_new_admission'] ?? true, FILTER_VALIDATE_BOOLEAN),
                ]);

                $lockedStudent->status = StudentStatus::Active;
                $lockedStudent->save();

                activity('student')
                    ->causedBy($actor)
                    ->performedOn($created)
                    ->event('student_readmitted')
                    ->withProperties([
                        'student_id' => $lockedStudent->id,
                        'enrollment_id' => $created->id,
                        'academic_year_id' => $section->academic_year_id,
                        'section_id' => $section->id,
                        'enrolled_on' => $enrolledOn->toDateString(),
                        'mode' => 'new_enrollment',
                    ])
                    ->log('Student re-admitted');

                return $created->refresh();
            });
        } catch (QueryException $exception) {
            $this->rethrowFriendlyStudentConstraintException($actor, $exception, '');
        }

        return new ReadmitStudentResult(
            enrollment: $enrollment,
            reinstated: false,
            feeSync: $this->syncEnrollmentFees($actor, $enrollment, $generateFeeCharges),
        );
    }

    /**
     * Reinstate a student who left during an academic year that is still open, reopening that enrollment as it was.
     *
     * This undoes a leaving recorded by mistake or a withdrawn TC application: the fee sync restores the charges cancelled at leaving.
     */
    public function reinstate(User $actor, Enrollment $enrollment, ?GenerateFeeCharges $generateFeeCharges = null): ReadmitStudentResult
    {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        $student = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->findOrFail($enrollment->student_id);

        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        $reinstated = $this->transactionWithBackoff(function () use ($actor, $school, $enrollment, $student): Enrollment {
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
                    'academic_year_id' => __('Cannot reinstate a student in a closed academic year.'),
                ]);
            }

            if ($lockedEnrollment->status !== EnrollmentStatus::Left) {
                throw ValidationException::withMessages([
                    'enrollment' => __('This enrollment is not marked as left. Reload the page to see its current status.'),
                ]);
            }

            $this->ensureFormerStudent($lockedSchool->id, $lockedStudent);
            $this->lockAndVerifySectionWithinLockedYear($lockedSchool->id, $lockedYear, $lockedEnrollment->section_id);

            $previousLeftOn = $lockedEnrollment->left_on?->toDateString();
            $previousReason = $lockedEnrollment->leaving_reason?->value;

            $lockedEnrollment->status = EnrollmentStatus::Active;
            $lockedEnrollment->left_on = null;
            $lockedEnrollment->leaving_reason = null;
            $lockedEnrollment->leaving_remarks = null;
            $lockedEnrollment->save();

            $lockedStudent->status = StudentStatus::Active;
            $lockedStudent->save();

            activity('student')
                ->causedBy($actor)
                ->performedOn($lockedEnrollment)
                ->event('student_readmitted')
                ->withProperties([
                    'student_id' => $lockedStudent->id,
                    'enrollment_id' => $lockedEnrollment->id,
                    'academic_year_id' => $lockedYear->id,
                    'previous_left_on' => $previousLeftOn,
                    'previous_leaving_reason' => $previousReason,
                    'mode' => 'reinstated',
                ])
                ->log('Student reinstated');

            return $lockedEnrollment->refresh();
        });

        return new ReadmitStudentResult(
            enrollment: $reinstated,
            reinstated: true,
            feeSync: $this->syncEnrollmentFees($actor, $reinstated, $generateFeeCharges),
        );
    }

    /**
     * Refuse to re-admit a student who is still enrolled somewhere in the school.
     */
    private function ensureFormerStudent(string $schoolId, Student $lockedStudent): void
    {
        $hasActiveEnrollment = Enrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('student_id', $lockedStudent->id)
            ->where('status', EnrollmentStatus::Active)
            ->exists();

        if ($lockedStudent->status === StudentStatus::Active || $hasActiveEnrollment) {
            throw ValidationException::withMessages([
                'student' => __('This student is still enrolled, so there is nothing to re-admit.'),
            ]);
        }
    }
}
