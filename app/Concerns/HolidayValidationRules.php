<?php

namespace App\Concerns;

use App\Actions\Students\Import\StudentImportColumns;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\Scopes\SchoolScope;
use App\Tenant\CurrentSchool;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

trait HolidayValidationRules
{
    /**
     * Get the validation rules used to validate holidays within the current school.
     *
     * @return array<string, array<int, Closure|Exists|Unique|string>>
     */
    protected function holidayRules(
        ?string $holidayId = null,
        ?string $schoolId = null,
        bool $checkAcademicYear = true,
        bool $checkDateUniqueness = true,
    ): array {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        $rules = [
            'date' => $this->holidayDateRules($holidayId, $resolvedSchoolId, $checkDateUniqueness),
            'name' => $this->holidayNameRules(),
        ];

        if ($checkAcademicYear) {
            $rules['academic_year_id'] = $this->holidayAcademicYearRules($resolvedSchoolId);
        }

        return $rules;
    }

    /**
     * Get validation rules for academic_year_id (exists in current school and not closed).
     *
     * @return array<int, Closure|Exists|string>
     */
    protected function holidayAcademicYearRules(?string $schoolId = null): array
    {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        return [
            'bail',
            'required',
            'string',
            'ulid',
            Rule::exists(AcademicYear::class, 'id')
                ->where(static fn ($query) => $query->where('school_id', $resolvedSchoolId)),
            static function (string $attribute, mixed $value, Closure $fail) use ($resolvedSchoolId): void {
                if (! is_string($value)) {
                    return;
                }

                $year = AcademicYear::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $resolvedSchoolId)
                    ->whereKey($value)
                    ->first(['id', 'closed_at']);

                if ($year?->isClosed()) {
                    $fail(__('The selected academic year is closed.'));
                }
            },
        ];
    }

    /**
     * Get validation rules for holiday date (YYYY-MM-DD, unique per school).
     *
     * @return array<int, Unique|string>
     */
    protected function holidayDateRules(
        ?string $holidayId = null,
        ?string $schoolId = null,
        bool $checkUniqueness = true,
    ): array {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        $rules = [
            'bail',
            'required',
            'string',
            'date_format:Y-m-d',
        ];

        if ($checkUniqueness) {
            $uniqueRule = Rule::unique(Holiday::class, 'date')
                ->where(static fn ($query) => $query->where('school_id', $resolvedSchoolId));

            if ($holidayId !== null) {
                $uniqueRule->ignore($holidayId);
            }

            $rules[] = $uniqueRule;
        }

        return $rules;
    }

    /**
     * Get validation rules for holiday name (max 100, rejects spreadsheet formula prefixes).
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
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }

                if (StudentImportColumns::startsWithDisallowedFormulaCharacter($value)) {
                    $fail(__('Holiday name cannot start with = or @.'));
                }
            },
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
            'date.required' => __('The holiday date is required.'),
            'date.date_format' => __('The holiday date must use the YYYY-MM-DD format.'),
            'date.unique' => __('A holiday is already recorded for this date.'),
            'name.required' => __('The holiday name is required.'),
            'name.max' => __('The holiday name may not exceed 100 characters.'),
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
            'date' => __('holiday date'),
            'name' => __('holiday name'),
        ];
    }
}
