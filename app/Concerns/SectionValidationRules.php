<?php

namespace App\Concerns;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Tenant\CurrentSchool;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

trait SectionValidationRules
{
    /**
     * Get the validation rules used to validate sections within the current school.
     *
     * @return array<string, array<int, Closure|Unique|string>>
     */
    protected function sectionRules(
        ?string $academicYearId = null,
        ?string $classId = null,
        ?string $sectionId = null,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
        bool $checkClass = true,
        bool $checkNameUniqueness = true,
        bool $checkClassTeacher = false,
    ): array {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        $rules = [
            'name' => $this->sectionNameRules($academicYearId, $classId, $sectionId, $resolvedSchoolId, $checkNameUniqueness),
            'capacity' => $this->sectionCapacityRules(),
            'room' => $this->sectionRoomRules(),
        ];

        if ($checkAcademicYear) {
            $rules['academic_year_id'] = $this->sectionAcademicYearRules($resolvedSchoolId);
        }

        if ($checkClass) {
            $rules['class_id'] = $this->sectionClassRules($resolvedSchoolId);
        }

        if ($checkClassTeacher) {
            $rules['class_teacher_user_id'] = $this->sectionClassTeacherRules();
        }

        return $rules;
    }

    /**
     * Get validation rules for academic_year_id (exists in current school and not closed) in a single query.
     *
     * @return array<int, Closure|string>
     */
    protected function sectionAcademicYearRules(?string $schoolId = null): array
    {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        return [
            'bail',
            'required',
            'string',
            'ulid',
            static function (string $attribute, mixed $value, Closure $fail) use ($resolvedSchoolId): void {
                if (! is_string($value)) {
                    return;
                }

                $year = AcademicYear::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $resolvedSchoolId)
                    ->whereKey($value)
                    ->first(['id', 'closed_at']);

                if (! $year instanceof AcademicYear) {
                    $fail(__('validation.exists', ['attribute' => __('academic year')]));

                    return;
                }

                if ($year->isClosed()) {
                    $fail(__('The selected academic year is closed.'));
                }
            },
        ];
    }

    /**
     * Get validation rules for class_id (exists in current school and not inactive) in a single query.
     *
     * @return array<int, Closure|string>
     */
    protected function sectionClassRules(?string $schoolId = null): array
    {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        return [
            'bail',
            'required',
            'string',
            'ulid',
            static function (string $attribute, mixed $value, Closure $fail) use ($resolvedSchoolId): void {
                if (! is_string($value)) {
                    return;
                }

                $schoolClass = SchoolClass::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $resolvedSchoolId)
                    ->whereKey($value)
                    ->first(['id', 'status']);

                if (! $schoolClass instanceof SchoolClass) {
                    $fail(__('validation.exists', ['attribute' => __('class')]));

                    return;
                }

                if ($schoolClass->isInactive()) {
                    $fail(__('The selected class is inactive.'));
                }
            },
        ];
    }

    /**
     * Get validation rules for section name (max 10, letters/digits/spaces, unique per school + year + class).
     *
     * @return array<int, Unique|string>
     */
    protected function sectionNameRules(
        ?string $academicYearId = null,
        ?string $classId = null,
        ?string $sectionId = null,
        ?string $schoolId = null,
        bool $checkUniqueness = true,
    ): array {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        $rules = [
            'bail',
            'required',
            'string',
            'max:10',
            'regex:/^[\pL\pN ]+\z/u',
        ];

        if ($checkUniqueness) {
            $uniqueRule = Rule::unique(Section::class, 'name')
                ->where(static fn ($query) => $query
                    ->where('school_id', $resolvedSchoolId)
                    ->where('academic_year_id', $academicYearId)
                    ->where('class_id', $classId));

            if ($sectionId !== null) {
                $uniqueRule->ignore($sectionId);
            }

            $rules[] = $uniqueRule;
        }

        return $rules;
    }

    /**
     * Get validation rules for optional section capacity (1-200).
     *
     * @return array<int, Closure|string>
     */
    protected function sectionCapacityRules(): array
    {
        return [
            'bail',
            'nullable',
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_int($value) && ! (is_string($value) && preg_match('/^\d+\z/', $value) === 1)) {
                    $fail(__('The section capacity must be a whole number.'));
                }
            },
            'integer',
            'min:'.Section::MIN_CAPACITY,
            'max:'.Section::MAX_CAPACITY,
        ];
    }

    /**
     * Get validation rules for optional room name (max 30).
     *
     * @return array<int, string>
     */
    protected function sectionRoomRules(): array
    {
        return ['bail', 'nullable', 'string', 'max:30'];
    }

    /**
     * Get validation rules for optional class teacher user ID.
     *
     * @return array<int, string>
     */
    protected function sectionClassTeacherRules(): array
    {
        return ['bail', 'nullable', 'string', 'ulid'];
    }

    /**
     * Get shared validation error messages for section inputs.
     *
     * @return array<string, string>
     */
    protected function sectionValidationMessages(): array
    {
        return [
            'academic_year_id.required' => __('Select an academic year for this section.'),
            'class_id.required' => __('Select a class for this section.'),
            'name.required' => __('The section name is required.'),
            'name.max' => __('The section name may not exceed 10 characters.'),
            'name.regex' => __('Section name may only contain letters, numbers, and spaces.'),
            'name.unique' => __('A section with this name already exists for the selected class and academic year.'),
            'capacity.integer' => __('The section capacity must be a whole number.'),
            'capacity.min' => __('The section capacity must be at least :min.', ['min' => Section::MIN_CAPACITY]),
            'capacity.max' => __('The section capacity may not exceed :max.', ['max' => Section::MAX_CAPACITY]),
            'room.max' => __('The room name may not exceed 30 characters.'),
            'class_teacher_user_id.string' => __('The selected user must have an active staff membership in this school.'),
            'class_teacher_user_id.ulid' => __('The selected user must have an active staff membership in this school.'),
        ];
    }

    /**
     * Get shared attribute labels for section validation error messages.
     *
     * @return array<string, string>
     */
    protected function sectionValidationAttributes(): array
    {
        return [
            'academic_year_id' => __('academic year'),
            'class_id' => __('class'),
            'name' => __('section name'),
            'capacity' => __('capacity'),
            'room' => __('room'),
            'class_teacher_user_id' => __('class teacher'),
        ];
    }
}
