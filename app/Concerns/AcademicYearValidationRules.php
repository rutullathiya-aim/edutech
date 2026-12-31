<?php

namespace App\Concerns;

use App\Enums\AcademicYearStatus;
use App\Models\AcademicYear;
use App\Rules\AcademicYearDateRange;
use App\Rules\AcademicYearName;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Unique;

trait AcademicYearValidationRules
{
    /**
     * Get the validation rules used to validate academic years within the current school.
     *
     * @param  int<0, max>  $startYearTolerance
     * @return array<string, array<int, Unique|ValidationRule|string>>
     */
    protected function academicYearRules(
        ?string $academicYearId = null,
        int $startYearTolerance = 0,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
        bool $checkDateOverlap = true,
    ): array {
        return [
            'name' => $this->academicYearNameRules($academicYearId, $startYearTolerance, $schoolId, $checkNameUniqueness),
            'starts_on' => $this->academicYearStartsOnRules(),
            'ends_on' => $this->academicYearEndsOnRules($academicYearId, $schoolId, $checkDateOverlap),
        ];
    }

    /**
     * Get validation rules for academic year name (sequential YYYY-YY matching starts_on year, unique per school).
     *
     * `max:20` stays ahead of the regex as a cheap length guard, and `\z` rejects a trailing newline that `$` would allow.
     *
     * @param  int<0, max>  $startYearTolerance
     * @return array<int, Unique|ValidationRule|string>
     */
    protected function academicYearNameRules(
        ?string $academicYearId = null,
        int $startYearTolerance = 0,
        ?string $schoolId = null,
        bool $checkUniqueness = true,
    ): array {
        $rules = [
            'bail',
            'required',
            'string',
            'max:20',
            'regex:/^\d{4}-\d{2}\z/',
            new AcademicYearName(startYearTolerance: $startYearTolerance),
        ];

        if ($checkUniqueness) {
            $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

            $uniqueRule = Rule::unique(AcademicYear::class, 'name')
                ->where(fn ($query) => $query->where('school_id', $resolvedSchoolId));

            if ($academicYearId !== null) {
                $uniqueRule->ignore($academicYearId);
            }

            $rules[] = $uniqueRule;
        }

        return $rules;
    }

    /**
     * Get validation rules for academic year start date.
     *
     * @return array<int, string>
     */
    protected function academicYearStartsOnRules(): array
    {
        return ['bail', 'required', 'string', 'date_format:Y-m-d'];
    }

    /**
     * Get validation rules for academic year end date, including max duration and overlap checks.
     *
     * @return array<int, ValidationRule|string>
     */
    protected function academicYearEndsOnRules(?string $academicYearId = null, ?string $schoolId = null, bool $checkOverlap = true): array
    {
        return [
            'bail',
            'required',
            'string',
            'date_format:Y-m-d',
            'after:starts_on',
            new AcademicYearDateRange($academicYearId, $schoolId, $checkOverlap),
        ];
    }

    /**
     * Get validation rules for the academic year lifecycle status.
     *
     * @return array<int, Enum|string>
     */
    protected function academicYearStatusRules(bool $allowClosed = false): array
    {
        $rule = Rule::enum(AcademicYearStatus::class);

        if (! $allowClosed) {
            $rule->except([AcademicYearStatus::Closed]);
        }

        return [
            'bail',
            'required',
            'string',
            $rule,
        ];
    }

    /**
     * Get shared validation error messages for academic year inputs.
     *
     * @return array<string, string>
     */
    protected function academicYearValidationMessages(): array
    {
        return [
            'name.required' => __('The academic year name is required.'),
            'name.max' => __('The academic year name may not exceed 20 characters.'),
            'name.regex' => __('The academic year name must use the YYYY-YY format (for example, 2026-27).'),
            'starts_on.required' => __('The start date is required.'),
            'starts_on.date_format' => __('The start date must use the YYYY-MM-DD format.'),
            'ends_on.required' => __('The end date is required.'),
            'ends_on.date_format' => __('The end date must use the YYYY-MM-DD format.'),
        ];
    }

    /**
     * Get localized attribute labels for academic year validation messages.
     *
     * @return array<string, string>
     */
    protected function academicYearValidationAttributes(): array
    {
        return [
            'name' => __('academic year name'),
            'starts_on' => __('start date'),
            'ends_on' => __('end date'),
            'status' => __('status'),
        ];
    }
}
