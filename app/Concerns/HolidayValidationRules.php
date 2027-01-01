<?php

namespace App\Concerns;

use App\Enums\HolidayType;
use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

trait HolidayValidationRules
{
    /**
     * Get the validation rules used to validate single-day or multi-day holidays within the current school.
     *
     * @return array<string, array<int, Closure|Enum|string>>
     */
    protected function holidayRules(
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
    ): array {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        $rules = [
            'starts_on' => $this->holidayStartsOnRules(),
            'ends_on' => $this->holidayEndsOnRules(),
            'name' => $this->holidayNameRules(),
            'type' => $this->holidayTypeRules(),
        ];

        if ($checkAcademicYear) {
            $rules['academic_year_id'] = $this->holidayAcademicYearRules($resolvedSchoolId);
        }

        return $rules;
    }

    /**
     * Get validation rules for academic_year_id (exists in current school and not closed) in a single query.
     *
     * @return array<int, Closure|string>
     */
    protected function holidayAcademicYearRules(?string $schoolId = null): array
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
     * Get validation rules for holiday start date (YYYY-MM-DD).
     *
     * @return array<int, string>
     */
    protected function holidayStartsOnRules(): array
    {
        return ['bail', 'required', 'string', 'date_format:Y-m-d'];
    }

    /**
     * Get validation rules for holiday end date (YYYY-MM-DD, on or after starts_on).
     *
     * @return array<int, string>
     */
    protected function holidayEndsOnRules(): array
    {
        return ['bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:starts_on'];
    }

    /**
     * Get validation rules for holiday name (max 100, rejects hidden characters and spreadsheet formula prefixes).
     *
     * @return array<int, Closure|string>
     */
    protected function holidayNameRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            'max:100',
            'regex:'.User::SAFE_NAME_REGEX,
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }

                if (Spreadsheet::startsWithDisallowedFormulaCharacter($value)) {
                    $fail(__('Holiday name cannot start with = or @.'));
                }
            },
        ];
    }

    /**
     * Get validation rules for holiday classification (General or Vacation).
     *
     * @return array<int, Enum|string>
     */
    protected function holidayTypeRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            Rule::enum(HolidayType::class),
        ];
    }

    /**
     * Get shared validation error messages for holiday inputs.
     *
     * @return array<string, string>
     */
    protected function holidayValidationMessages(): array
    {
        return [
            'academic_year_id.required' => __('Select an academic year for this holiday.'),
            'starts_on.required' => __('The holiday start date is required.'),
            'starts_on.date_format' => __('The holiday start date must use the YYYY-MM-DD format.'),
            'ends_on.required' => __('The holiday end date is required.'),
            'ends_on.date_format' => __('The holiday end date must use the YYYY-MM-DD format.'),
            'ends_on.after_or_equal' => __('The holiday end date must be on or after the start date.'),
            'name.required' => __('The holiday name is required.'),
            'name.max' => __('The holiday name may not exceed 100 characters.'),
            'name.regex' => __('The holiday name contains characters that are not allowed.'),
            'type.required' => __('Select a holiday type.'),
        ];
    }

    /**
     * Get localized attribute labels for holiday validation messages.
     *
     * @return array<string, string>
     */
    protected function holidayValidationAttributes(): array
    {
        return [
            'academic_year_id' => __('academic year'),
            'starts_on' => __('from date'),
            'ends_on' => __('to date'),
            'name' => __('holiday name'),
            'type' => __('holiday type'),
        ];
    }
}
