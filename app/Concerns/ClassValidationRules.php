<?php

namespace App\Concerns;

use App\Enums\SchoolClassStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Unique;

trait ClassValidationRules
{
    /**
     * Get the validation rules used to validate classes within the current school.
     *
     * @return array<string, array<int, Closure|Unique|string>>
     */
    protected function classRules(
        ?string $classId = null,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
    ): array {
        return [
            'name' => $this->classNameRules($classId, $schoolId, $checkNameUniqueness),
            'short_name' => $this->classShortNameRules(),
            'sort_order' => $this->classSortOrderRules(),
        ];
    }

    /**
     * Get validation rules for class name (unique per current school).
     *
     * @return array<int, Unique|string>
     */
    protected function classNameRules(?string $classId = null, ?string $schoolId = null, bool $checkUniqueness = true): array
    {
        $rules = [
            'bail',
            'required',
            'string',
            'max:30',
            'regex:'.User::SAFE_NAME_REGEX,
        ];

        if ($checkUniqueness) {
            $rules[] = $this->schoolUniqueRule('name', $classId, $schoolId);
        }

        return $rules;
    }

    /**
     * Get validation rules for optional class short name.
     *
     * @return array<int, string>
     */
    protected function classShortNameRules(): array
    {
        return ['bail', 'nullable', 'string', 'max:10', 'regex:'.User::SAFE_NAME_REGEX];
    }

    /**
     * Get validation rules for class sort order (0-50 per school; collisions are shifted by actions).
     *
     * @return array<int, Closure|string>
     */
    protected function classSortOrderRules(): array
    {
        return [
            'bail',
            'required',
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+\z/', $value) === 1)) {
                    $fail(__('The sort order must be an integer.'));
                }
            },
            'integer',
            'min:'.SchoolClass::MIN_SORT_ORDER,
            'max:'.SchoolClass::MAX_SORT_ORDER,
        ];
    }

    /**
     * Get validation rules for class status (active or inactive).
     *
     * @return array<int, Enum|string>
     */
    protected function classStatusRules(bool $allowInactive = false): array
    {
        $rule = Rule::enum(SchoolClassStatus::class);

        if (! $allowInactive) {
            $rule->except([SchoolClassStatus::Inactive]);
        }

        return [
            'bail',
            'required',
            'string',
            $rule,
        ];
    }

    /**
     * Get shared validation error messages for class inputs.
     *
     * @return array<string, string>
     */
    protected function classValidationMessages(): array
    {
        return [
            'name.required' => __('The class name is required.'),
            'name.max' => __('The class name may not exceed 30 characters.'),
            'name.regex' => __('The class name contains characters that are not allowed.'),
            'short_name.max' => __('The short name may not exceed 10 characters.'),
            'short_name.regex' => __('The short name contains characters that are not allowed.'),
            'sort_order.required' => __('The sort order is required.'),
            'sort_order.integer' => __('The sort order must be an integer.'),
            'sort_order.min' => __('The sort order must be at least :min.', ['min' => SchoolClass::MIN_SORT_ORDER]),
            'sort_order.max' => __('The sort order may not exceed :max.', ['max' => SchoolClass::MAX_SORT_ORDER]),
        ];
    }

    /**
     * Get localized attribute labels for class validation messages.
     *
     * @return array<string, string>
     */
    protected function classValidationAttributes(): array
    {
        return [
            'name' => __('class name'),
            'short_name' => __('short name'),
            'sort_order' => __('sort order'),
            'status' => __('status'),
        ];
    }

    /**
     * Build a tenant-scoped unique rule for the given class column.
     */
    private function schoolUniqueRule(string $column, ?string $classId = null, ?string $schoolId = null): Unique
    {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        $uniqueRule = Rule::unique(SchoolClass::class, $column)
            ->where(fn ($query) => $query->where('school_id', $resolvedSchoolId));

        if ($classId !== null) {
            $uniqueRule->ignore($classId);
        }

        return $uniqueRule;
    }
}
