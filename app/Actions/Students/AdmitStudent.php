<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Concerns\ValidatesStudentPayload;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdmitStudent
{
    use InteractsWithStudentRecords, ValidatesStudentPayload;

    /**
     * Atomically admit a new student, create or link 1 to 3 guardians, record DPDP consent, and enroll them.
     *
     * Without an explicit `enrolled_on`, the student is enrolled on the admission date clamped into the locked academic year.
     * Without an explicit `is_new_admission`, a student admitted in or shortly before the session counts as a new admission.
     * Once the admission commits, the student's fee charges are generated from the fee structure.
     *
     * @param  array<string, mixed>  $studentData
     * @param  list<array<string, mixed>>  $guardiansData
     * @param  array<string, mixed>  $enrollmentData
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Guardian|AcademicYear|Section|SchoolClass>
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        array $studentData,
        array $guardiansData,
        array $enrollmentData,
        bool $consentConfirmed,
    ): Student {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Student::class);

        $normalizedStudent = $this->normalizeStudentInput($studentData);
        $normalizedGuardians = array_map(
            fn (array $guardian): array => $this->normalizeGuardianInput($guardian),
            $guardiansData,
        );
        $normalizedEnrollment = $this->normalizeEnrollmentInput($enrollmentData);
        $attemptedAdmissionNo = (string) ($normalizedStudent['admission_no'] ?? '');

        try {
            $student = $this->transactionWithBackoff(function () use (
                $actor,
                $school,
                $normalizedStudent,
                $normalizedGuardians,
                $normalizedEnrollment,
                $consentConfirmed,
                $attemptedAdmissionNo,
            ): Student {
                $lockedSchool = $this->lockSchool($school->id);
                $this->authorizeLockedActor($actor, $lockedSchool->id, 'create', Student::class);

                $canViewSensitive = Gate::forUser($actor)->allows('viewSensitive', Student::class);
                $scopedStudentInput = $canViewSensitive
                    ? $normalizedStudent
                    : Arr::except($normalizedStudent, Student::VIEW_SENSITIVE_FIELDS);

                $academicYearId = $normalizedEnrollment['academic_year_id'];
                $sectionId = $normalizedEnrollment['section_id'];
                $classId = $normalizedEnrollment['class_id'];
                $normalizedEnrollment['enrolled_on'] ??= $this->defaultEnrollmentDate(
                    $lockedSchool->id,
                    $academicYearId,
                    $scopedStudentInput['admission_date'] ?? null,
                );

                $rules = array_merge(
                    $this->studentProfileRules($lockedSchool->id, null, $scopedStudentInput['date_of_birth'] ?? null),
                    $this->enrollmentPlacementRules($lockedSchool->id, $academicYearId, $sectionId, $classId),
                    $this->admitGuardiansRules($lockedSchool->id),
                    ['consent_confirmed' => ['bail', 'required', 'accepted']],
                );

                $payload = array_merge($scopedStudentInput, $normalizedEnrollment, [
                    'guardians' => $normalizedGuardians,
                    'consent_confirmed' => $consentConfirmed,
                ]);

                $validated = $this->validateWithFriendlyAdmissionSuggestion(
                    $actor,
                    $lockedSchool->id,
                    $payload,
                    $rules,
                    $attemptedAdmissionNo,
                    messages: [
                        'name.regex' => $this->studentNameRegexMessage(),
                        'guardians.*.name.required_without' => __("Enter this guardian's name, or remove the row if it does not apply."),
                        'guardians.*.name.regex' => $this->guardianNameRegexMessage(),
                    ],
                );

                $enrolledOn = (string) $validated['enrolled_on'];

                $section = $this->lockAndVerifyEnrollableSection(
                    $lockedSchool->id,
                    (string) $validated['academic_year_id'],
                    (string) $validated['section_id'],
                    $enrolledOn,
                );

                $linkedIds = collect($normalizedGuardians)
                    ->pluck('guardian_id')
                    ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $lockedGuardians = $linkedIds !== []
                    ? Guardian::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $lockedSchool->id)
                        ->whereIn('id', $linkedIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id')
                    : collect();

                $this->assertGuardianInvariants($lockedSchool->id, $normalizedGuardians, $lockedGuardians);

                $studentAttributes = $this->extractStudentAttributes($validated);

                if (! $canViewSensitive) {
                    $studentAttributes = Arr::except($studentAttributes, Student::VIEW_SENSITIVE_FIELDS);
                }

                $student = new Student($studentAttributes);
                $student->school_id = $lockedSchool->id;
                $student->status = StudentStatus::Active;
                $student->consent_recorded_at = now();
                $student->consent_recorded_by = $actor->id;
                $student->save();

                foreach ($normalizedGuardians as $guardianInput) {
                    $guardianId = $guardianInput['guardian_id'];

                    if (is_string($guardianId) && $guardianId !== '') {
                        $guardian = $lockedGuardians->get($guardianId);

                        if (! $guardian instanceof Guardian) {
                            $guardian = Guardian::query()
                                ->withoutGlobalScope(SchoolScope::class)
                                ->where('school_id', $lockedSchool->id)
                                ->whereKey($guardianId)
                                ->lockForUpdate()
                                ->firstOrFail();
                        }
                    } else {
                        $guardian = Guardian::create([
                            'name' => $guardianInput['name'],
                            'mobile' => $guardianInput['mobile'],
                            'email' => $guardianInput['email'],
                            'occupation' => $guardianInput['occupation'],
                        ]);
                    }

                    StudentGuardian::create([
                        'student_id' => $student->id,
                        'guardian_id' => $guardian->id,
                        'relationship' => $guardianInput['relationship'],
                        'is_primary' => $guardianInput['is_primary'],
                    ]);
                }

                $isNewAdmission = $validated['is_new_admission'] ?? null;

                if ($isNewAdmission === null) {
                    $academicYear = AcademicYear::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $lockedSchool->id)
                        ->whereKey($section->academic_year_id)
                        ->firstOrFail();

                    $isNewAdmission = Enrollment::suggestsNewAdmission($student->admission_date, $academicYear);
                }

                Enrollment::create([
                    'student_id' => $student->id,
                    'academic_year_id' => $section->academic_year_id,
                    'section_id' => $section->id,
                    'roll_number' => $validated['roll_number'] ?? null,
                    'status' => EnrollmentStatus::Active,
                    'enrolled_on' => $enrolledOn,
                    'is_new_admission' => (bool) $isNewAdmission,
                ]);

                return $student->load([
                    'enrollments.section.schoolClass',
                    'enrollments.academicYear',
                    'studentGuardians.guardian',
                    'guardians',
                ]);
            });
        } catch (QueryException $exception) {
            $this->rethrowFriendlyStudentConstraintException($actor, $exception, $attemptedAdmissionNo);
        }

        $enrollment = $student->enrollments->first();

        if ($enrollment instanceof Enrollment) {
            $this->syncEnrollmentFees($actor, $enrollment);
        }

        return $student;
    }

    /**
     * Lock the selected academic year and clamp the admission date into it, or return the admission date unchanged for validation to judge.
     */
    private function defaultEnrollmentDate(string $schoolId, ?string $academicYearId, mixed $admissionDate): mixed
    {
        if ($academicYearId === null || ! Str::isUlid($academicYearId) || ! is_string($admissionDate)) {
            return $admissionDate;
        }

        $parsedAdmissionDate = CarbonImmutable::createFromFormat('!Y-m-d', $admissionDate);

        if (! $parsedAdmissionDate instanceof CarbonImmutable || $parsedAdmissionDate->toDateString() !== $admissionDate) {
            return $admissionDate;
        }

        $academicYear = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($academicYearId)
            ->lockForUpdate()
            ->first();

        return $academicYear instanceof AcademicYear
            ? $academicYear->resolveEnrollmentDate($parsedAdmissionDate)->toDateString()
            : $admissionDate;
    }

    /**
     * Build nested validation rules for the 1 to 3 guardians on admission.
     *
     * @return array<string, array<int, mixed>>
     */
    private function admitGuardiansRules(string $schoolId): array
    {
        $linkRules = $this->guardianLinkRules($schoolId);

        return [
            'guardians' => ['bail', 'required', 'array', 'min:1', 'max:3'],
            'guardians.*.guardian_id' => $linkRules['guardian_id'],
            'guardians.*.name' => ['bail', 'required_without:guardians.*.guardian_id', 'nullable', 'string', 'max:150', 'regex:'.User::SAFE_NAME_REGEX],
            'guardians.*.mobile' => $linkRules['mobile'],
            'guardians.*.email' => $linkRules['email'],
            'guardians.*.occupation' => $linkRules['occupation'],
            'guardians.*.relationship' => $linkRules['relationship'],
            'guardians.*.is_primary' => $linkRules['is_primary'],
        ];
    }

    /**
     * Verify primary guardian, duplicate guardian link, and primary-mobile invariants using locked guardian records.
     *
     * @param  list<array<string, mixed>>  $normalizedGuardians
     * @param  Collection<string, Guardian>  $lockedGuardians
     */
    private function assertGuardianInvariants(string $schoolId, array $normalizedGuardians, Collection $lockedGuardians): void
    {
        $primaryGuardians = collect($normalizedGuardians)
            ->filter(static fn (array $guardian): bool => (bool) ($guardian['is_primary'] ?? false))
            ->values();

        if ($primaryGuardians->count() !== 1) {
            throw ValidationException::withMessages([
                'guardians' => __('Exactly one guardian must be marked as the primary contact.'),
            ]);
        }

        $linkedGuardianIds = collect($normalizedGuardians)
            ->pluck('guardian_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->values();

        if ($linkedGuardianIds->count() !== $linkedGuardianIds->unique()->count()) {
            throw ValidationException::withMessages([
                'guardians' => __('The same guardian cannot be linked twice to the same student.'),
            ]);
        }

        /** @var array<string, mixed> $primaryGuardian */
        $primaryGuardian = $primaryGuardians->first();
        $primaryGuardianId = $primaryGuardian['guardian_id'] ?? null;

        if (is_string($primaryGuardianId) && $primaryGuardianId !== '') {
            $lockedPrimary = $lockedGuardians->get($primaryGuardianId)
                ?? Guardian::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId)
                    ->whereKey($primaryGuardianId)
                    ->first(['id', 'mobile']);

            $primaryHasMobile = $lockedPrimary instanceof Guardian && $lockedPrimary->mobile !== null;
        } else {
            $primaryHasMobile = is_string($primaryGuardian['mobile'] ?? null) && $primaryGuardian['mobile'] !== '';
        }

        if (! $primaryHasMobile) {
            throw ValidationException::withMessages([
                'guardians' => __('The primary guardian must have a mobile number.'),
            ]);
        }
    }

    /**
     * Pick fillable student attributes from the validated payload.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function extractStudentAttributes(array $validated): array
    {
        $fillableKeys = (new Student)->getFillable();

        return array_intersect_key($validated, array_flip($fillableKeys));
    }
}
