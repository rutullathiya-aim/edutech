<?php

namespace App\Actions\Students\Concerns;

use App\Actions\Fees\Data\EnrollmentFeeSync;
use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Students\SuggestAdmissionNumber;
use App\Concerns\InteractsWithTenantActions;
use App\Enums\FeeSyncOutcome;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Shared locking, optimistic-concurrency, authorization, and constraint helpers for student actions.
 *
 * Canonical lock order: school -> academic_year -> section -> school_class -> student -> enrollment / guardians (sorted by id) -> student_guardian.
 * Take the initial locks inside transactionWithBackoff() before any plain read so InnoDB snapshots see the latest committed state.
 */
trait InteractsWithStudentRecords
{
    use InteractsWithTenantActions;

    /**
     * Fail with 404 before locking if the target student belongs to another school tenant.
     *
     * @throws ModelNotFoundException<Student>
     */
    protected function ensureStudentBelongsToSchool(Student $student, string $schoolId): void
    {
        if ($student->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(Student::class, [$student->id]);
        }
    }

    /**
     * Lock one of the school's students for update inside a transaction.
     *
     * @throws ModelNotFoundException<Student>
     */
    protected function lockStudent(string $schoolId, string $studentId): Student
    {
        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($studentId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock the target student inside the specified school, verify active membership, and authorize the actor.
     *
     * @throws ModelNotFoundException<Student>
     */
    protected function lockAndAuthorizeStudent(User $actor, string $schoolId, Student $student, string $ability = 'update'): Student
    {
        $lockedStudent = $this->lockStudent($schoolId, $student->id);

        $this->authorizeLockedActor($actor, $schoolId, $ability, $lockedStudent);

        return $lockedStudent;
    }

    /**
     * Require and verify the version token so callers cannot silently overwrite another session's student edits.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedVersion(Student $lockedStudent, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'student' => __('A valid version token is required to update this student.'),
            ]);
        }

        if (! hash_equals($lockedStudent->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'student' => __('This student record was updated in another session. Reload the page and try again.'),
            ]);
        }
    }

    /**
     * Lock and verify that a target section belongs to an open academic year, date window, and an active class.
     */
    protected function lockAndVerifyEnrollableSection(
        string $schoolId,
        string $academicYearId,
        string $sectionId,
        DateTimeInterface|string|null $enrolledOn = null,
    ): Section {
        $academicYear = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($academicYearId)
            ->lockForUpdate()
            ->firstOrFail();

        return $this->lockAndVerifySectionWithinLockedYear($schoolId, $academicYear, $sectionId, $enrolledOn);
    }

    /**
     * Lock and verify that a section belongs to an already-locked open academic year and active class.
     */
    protected function lockAndVerifySectionWithinLockedYear(
        string $schoolId,
        AcademicYear $lockedAcademicYear,
        string $sectionId,
        DateTimeInterface|string|null $enrolledOn = null,
    ): Section {
        if ($lockedAcademicYear->isClosed()) {
            throw ValidationException::withMessages([
                'academic_year_id' => __('Cannot enroll a student in a closed academic year.'),
            ]);
        }

        if ($enrolledOn !== null) {
            $date = CarbonImmutable::parse($enrolledOn)->startOfDay();

            if ($date->lessThan($lockedAcademicYear->starts_on) || $date->greaterThan($lockedAcademicYear->ends_on)) {
                throw ValidationException::withMessages([
                    'enrolled_on' => __('The enrollment date must fall within the selected academic year.'),
                ]);
            }
        }

        $section = Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($sectionId)
            ->where('academic_year_id', $lockedAcademicYear->id)
            ->lockForUpdate()
            ->firstOrFail();

        $schoolClass = SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($section->class_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($schoolClass->isInactive()) {
            throw ValidationException::withMessages([
                'section_id' => __('Cannot enroll a student into a section of an inactive class.'),
            ]);
        }

        return $section;
    }

    /**
     * Validate student payload and surface a friendly suggestion when the admission number collides.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    protected function validateWithFriendlyAdmissionSuggestion(
        User $actor,
        string $schoolId,
        array $payload,
        array $rules,
        string $attemptedAdmissionNo,
        ?string $ignoreStudentId = null,
        array $messages = [],
    ): array {
        $validator = Validator::make($payload, $rules, $messages);

        if ($validator->fails()) {
            $errors = $validator->errors();

            if ($errors->has('admission_no') && $attemptedAdmissionNo !== '') {
                $collisionExists = Student::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId)
                    ->where('admission_no', $attemptedAdmissionNo)
                    ->when($ignoreStudentId !== null, static fn ($query) => $query->whereKeyNot($ignoreStudentId))
                    ->exists();

                if ($collisionExists) {
                    $errors->forget('admission_no');
                    $errors->add('admission_no', $this->buildAdmissionTakenMessage($actor, $attemptedAdmissionNo));
                }
            }

            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    /**
     * Build a friendly admission number collision message with a next suggestion when available.
     */
    protected function buildAdmissionTakenMessage(User $actor, string $attemptedAdmissionNo): string
    {
        $suggestion = (new SuggestAdmissionNumber)->handle($actor, $attemptedAdmissionNo);

        if ($suggestion !== null) {
            return __('Admission number :no is already taken, try :suggestion.', [
                'no' => $attemptedAdmissionNo,
                'suggestion' => $suggestion,
            ]);
        }

        return __('Admission number :no is already taken.', [
            'no' => $attemptedAdmissionNo,
        ]);
    }

    /**
     * Convert database unique constraint races on student or roll fields into friendly validation errors.
     *
     * @throws QueryException
     * @throws ValidationException
     */
    protected function rethrowFriendlyStudentConstraintException(
        User $actor,
        QueryException $exception,
        string $attemptedAdmissionNo,
    ): never {
        $message = strtolower($exception->getMessage());

        if (
            str_contains($message, 'students_school_admission_unique')
            || str_contains($message, 'students.admission_no')
        ) {
            throw ValidationException::withMessages([
                'admission_no' => $this->buildAdmissionTakenMessage($actor, $attemptedAdmissionNo),
            ]);
        }

        if (
            str_contains($message, 'students_school_apaar_unique')
            || str_contains($message, 'students.apaar_id')
        ) {
            throw ValidationException::withMessages([
                'apaar_id' => __('This APAAR ID is already registered for another student in this school.'),
            ]);
        }

        if (
            str_contains($message, 'enr_school_section_roll_unique')
            || str_contains($message, 'enrollments.roll_number')
        ) {
            throw ValidationException::withMessages([
                'roll_number' => __('That roll number is already assigned in the selected section.'),
            ]);
        }

        throw $exception;
    }

    /**
     * Bring an enrollment's fee charges in line with the fee structure after a committed student change.
     *
     * Runs after the student change has committed, in its own transaction, so a fee problem never undoes
     * the student change. A failure is reported and the charges can be synced again from the Fees tab.
     */
    protected function syncEnrollmentFees(User $actor, Enrollment $enrollment, ?GenerateFeeCharges $generateFeeCharges = null): EnrollmentFeeSync
    {
        try {
            $result = ($generateFeeCharges ?? app(GenerateFeeCharges::class))->syncEnrollment($actor, $enrollment);
        } catch (Throwable $exception) {
            report($exception);

            return new EnrollmentFeeSync(FeeSyncOutcome::Failed);
        }

        return $result === null
            ? new EnrollmentFeeSync(FeeSyncOutcome::NotSetUp)
            : new EnrollmentFeeSync(FeeSyncOutcome::Synced, $result);
    }
}
