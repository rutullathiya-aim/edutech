<?php

namespace App\Concerns;

use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Enums\GuardianRelationship;
use App\Enums\IndianState;
use App\Enums\Religion;
use App\Enums\SocialCategory;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\IndianDate;
use App\Support\MobileNumber;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Throwable;

trait StudentValidationRules
{
    /**
     * Get validation rules for creating or updating a student profile within a school.
     *
     * @return array<string, array<int, Closure|Enum|Unique|ValidationRule|string>>
     */
    protected function studentProfileRules(
        string $schoolId,
        ?string $ignoreStudentId = null,
        mixed $dateOfBirth = null,
    ): array {
        $uniqueAdmissionRule = Rule::unique(Student::class, 'admission_no')
            ->where(static fn ($query) => $query->where('school_id', $schoolId));

        $uniqueApaarRule = Rule::unique(Student::class, 'apaar_id')
            ->where(static fn ($query) => $query->where('school_id', $schoolId));

        if ($ignoreStudentId !== null) {
            $uniqueAdmissionRule->ignore($ignoreStudentId);
            $uniqueApaarRule->ignore($ignoreStudentId);
        }

        return [
            'admission_no' => ['bail', 'required', 'string', 'max:30', $uniqueAdmissionRule],
            'admission_date' => $this->studentAdmissionDateRules($dateOfBirth),
            'name' => ['bail', 'required', 'string', 'max:150', 'regex:'.User::SAFE_NAME_REGEX],
            'date_of_birth' => $this->studentDateOfBirthRules(),
            'gender' => ['bail', 'required', 'string', Rule::enum(Gender::class)],
            'social_category' => ['bail', 'nullable', 'string', Rule::enum(SocialCategory::class)],
            'religion' => ['bail', 'nullable', 'string', Rule::enum(Religion::class)],
            'nationality' => ['bail', 'nullable', 'string', 'max:50'],
            'mother_tongue' => ['bail', 'nullable', 'string', 'max:50'],
            'blood_group' => ['bail', 'nullable', 'string', Rule::enum(BloodGroup::class)],
            'apaar_id' => ['bail', 'nullable', 'string', 'regex:/^[0-9]{12}$/', $uniqueApaarRule],
            'pen' => ['bail', 'nullable', 'string', 'regex:/^[0-9]{11}$/'],
            'aadhaar_last4' => ['bail', 'nullable', 'string', 'regex:/^[0-9]{4}$/'],
            'address_line' => ['bail', 'nullable', 'string', 'max:255'],
            'city' => ['bail', 'nullable', 'string', 'max:100'],
            'state' => ['bail', 'nullable', 'string', Rule::enum(IndianState::class)],
            'pincode' => ['bail', 'nullable', 'string', 'regex:/^[1-9][0-9]{5}$/'],
            'previous_school' => ['bail', 'nullable', 'string', 'max:150'],
            'previous_tc_no' => ['bail', 'nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Get the message shown when a student name contains control, zero-width, or BiDi override characters.
     */
    protected function studentNameRegexMessage(): string
    {
        return __('The student name contains characters that are not allowed.');
    }

    /**
     * Get the message shown when a guardian name contains control, zero-width, or BiDi override characters.
     */
    protected function guardianNameRegexMessage(): string
    {
        return __('The guardian name contains characters that are not allowed.');
    }

    /**
     * Get validation rules for admission date (on or after date of birth, and not more than one year in the future).
     *
     * @return array<int, Closure|string>
     */
    protected function studentAdmissionDateRules(mixed $dateOfBirth = null): array
    {
        return [
            'bail',
            'required',
            'date',
            static function (string $attribute, mixed $value, Closure $fail) use ($dateOfBirth): void {
                if (! is_string($value) && ! $value instanceof DateTimeInterface) {
                    return;
                }

                $admissionDate = CarbonImmutable::parse($value)->startOfDay();
                $today = CurrentSchool::get()?->today() ?? IndianDate::today();
                $maxAllowedDate = $today->addYear()->startOfDay();

                if ($admissionDate->greaterThan($maxAllowedDate)) {
                    $fail(__('The admission date cannot be more than one year in the future.'));

                    return;
                }

                if (is_string($dateOfBirth) || $dateOfBirth instanceof DateTimeInterface) {
                    try {
                        $dob = CarbonImmutable::parse($dateOfBirth)->startOfDay();
                    } catch (Throwable) {
                        return;
                    }

                    if ($admissionDate->lessThan($dob)) {
                        $fail(__('The admission date must be on or after the date of birth.'));
                    }
                }
            },
        ];
    }

    /**
     * Get validation rules for student date of birth (in the past, student aged 2 to 20 years).
     *
     * @return array<int, Closure|string>
     */
    protected function studentDateOfBirthRules(): array
    {
        return [
            'bail',
            'required',
            'date',
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) && ! $value instanceof DateTimeInterface) {
                    return;
                }

                $dob = CarbonImmutable::parse($value)->startOfDay();
                $today = CurrentSchool::get()?->today() ?? IndianDate::today();

                if ($dob->greaterThanOrEqualTo($today)) {
                    $fail(__('The date of birth must be a date before today.'));

                    return;
                }

                if ($dob->greaterThan($today->subYears(2)) || $dob->lessThan($today->subYears(20))) {
                    $fail(__('The date of birth must indicate a student aged between 2 and 20 years.'));
                }
            },
        ];
    }

    /**
     * Get validation rules for attaching or creating a single guardian link.
     *
     * @return array<string, array<int, Closure|Enum|Exists|ValidationRule|string>>
     */
    protected function guardianLinkRules(string $schoolId): array
    {
        return [
            'guardian_id' => [
                'bail',
                'nullable',
                'string',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ! Str::isUlid($value)) {
                        $fail(__('The selected guardian is invalid.'));
                    }
                },
                Rule::exists(Guardian::class, 'id')->where(static fn ($query) => $query->where('school_id', $schoolId)),
            ],
            'name' => ['bail', 'required_without:guardian_id', 'nullable', 'string', 'max:150', 'regex:'.User::SAFE_NAME_REGEX],
            'mobile' => ['bail', 'nullable', 'string', 'regex:'.MobileNumber::REGEX],
            'email' => ['bail', 'nullable', 'string', 'email', 'max:255'],
            'occupation' => ['bail', 'nullable', 'string', 'max:100'],
            'relationship' => ['bail', 'required', 'string', Rule::enum(GuardianRelationship::class)],
            'is_primary' => ['bail', 'boolean'],
        ];
    }

    /**
     * Get validation rules for updating an existing guardian's directory profile.
     *
     * @return array<string, array<int, string>>
     */
    protected function guardianProfileRules(bool $mobileRequired = false): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'max:150', 'regex:'.User::SAFE_NAME_REGEX],
            'mobile' => ['bail', $mobileRequired ? 'required' : 'nullable', 'string', 'regex:'.MobileNumber::REGEX],
            'email' => ['bail', 'nullable', 'string', 'email', 'max:255'],
            'occupation' => ['bail', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * Get validation rules for placing a student into an academic year and section.
     *
     * @return array<string, array<int, Closure|Exists|Unique|ValidationRule|string>>
     */
    protected function enrollmentPlacementRules(
        string $schoolId,
        ?string $academicYearId,
        ?string $sectionId,
        ?string $classId = null,
        ?string $ignoreEnrollmentId = null,
    ): array {
        $rollUniqueRule = Rule::unique(Enrollment::class, 'roll_number')
            ->where(static fn ($query) => $query
                ->where('school_id', $schoolId)
                ->where('section_id', $sectionId ?? ''));

        if ($ignoreEnrollmentId !== null) {
            $rollUniqueRule->ignore($ignoreEnrollmentId);
        }

        return [
            'is_new_admission' => ['nullable', 'boolean'],
            'academic_year_id' => [
                'bail',
                'required',
                'string',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ! Str::isUlid($value)) {
                        $fail(__('The selected academic year is invalid.'));
                    }
                },
                Rule::exists(AcademicYear::class, 'id')->where(static fn ($query) => $query->where('school_id', $schoolId)),
                static function (string $attribute, mixed $value, Closure $fail) use ($schoolId): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $year = AcademicYear::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->whereKey($value)
                        ->first(['id', 'closed_at']);

                    if ($year?->isClosed()) {
                        $fail(__('Cannot enroll a student in a closed academic year.'));
                    }
                },
            ],
            'section_id' => [
                'bail',
                'required',
                'string',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ! Str::isUlid($value)) {
                        $fail(__('The selected section is invalid.'));
                    }
                },
                Rule::exists(Section::class, 'id')->where(static function ($query) use ($schoolId, $academicYearId, $classId): void {
                    $query->where('school_id', $schoolId);

                    if ($academicYearId !== null) {
                        $query->where('academic_year_id', $academicYearId);
                    }

                    if ($classId !== null) {
                        $query->where('class_id', $classId);
                    }
                }),
                static function (string $attribute, mixed $value, Closure $fail) use ($schoolId): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $section = Section::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->whereKey($value)
                        ->with('schoolClass:id,school_id,status')
                        ->first(['id', 'class_id']);

                    if ($section?->schoolClass?->isInactive()) {
                        $fail(__('Cannot enroll a student into a section of an inactive class.'));
                    }
                },
            ],
            'roll_number' => ['bail', 'nullable', 'integer', 'min:1', 'max:65535', $rollUniqueRule],
            'enrolled_on' => [
                'bail',
                'required',
                'date',
                static function (string $attribute, mixed $value, Closure $fail) use ($schoolId, $academicYearId): void {
                    if ($academicYearId === null || ! Str::isUlid($academicYearId) || (! is_string($value) && ! $value instanceof DateTimeInterface)) {
                        return;
                    }

                    $academicYear = AcademicYear::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->whereKey($academicYearId)
                        ->first(['id', 'starts_on', 'ends_on']);

                    if (! $academicYear instanceof AcademicYear) {
                        return;
                    }

                    $enrolledOn = CarbonImmutable::parse($value)->startOfDay();

                    if ($enrolledOn->lessThan($academicYear->starts_on) || $enrolledOn->greaterThan($academicYear->ends_on)) {
                        $fail(__('The enrollment date must fall within the selected academic year.'));
                    }
                },
            ],
        ];
    }
}
