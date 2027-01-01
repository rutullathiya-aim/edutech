<?php

namespace App\Concerns;

use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Unique;

trait SubjectValidationRules
{
    /**
     * Get the validation rules used to validate subject attributes within the current school.
     *
     * @return array<string, array<int, Enum|Unique|string>>
     */
    protected function subjectRules(
        ?string $subjectId = null,
        ?string $schoolId = null,
        bool $checkNameUniqueness = true,
        bool $checkCodeUniqueness = true,
    ): array {
        return [
            'name' => $this->subjectNameRules($subjectId, $schoolId, $checkNameUniqueness),
            'code' => $this->subjectCodeRules($subjectId, $schoolId, $checkCodeUniqueness),
            'kind' => $this->subjectKindRules(),
        ];
    }

    /**
     * Get validation rules for subject name (unique per current school).
     *
     * @return array<int, Unique|string>
     */
    protected function subjectNameRules(
        ?string $subjectId = null,
        ?string $schoolId = null,
        bool $checkUniqueness = true,
    ): array {
        $rules = [
            'bail',
            'required',
            'string',
            'max:60',
            'regex:'.User::SAFE_NAME_REGEX,
        ];

        if ($checkUniqueness) {
            $rules[] = $this->schoolUniqueRule('name', $subjectId, $schoolId);
        }

        return $rules;
    }

    /**
     * Get validation rules for optional subject code (unique per current school when set).
     *
     * @return array<int, Unique|string>
     */
    protected function subjectCodeRules(
        ?string $subjectId = null,
        ?string $schoolId = null,
        bool $checkUniqueness = true,
    ): array {
        $rules = [
            'bail',
            'nullable',
            'string',
            'max:20',
            'regex:'.User::SAFE_NAME_REGEX,
        ];

        if ($checkUniqueness) {
            $rules[] = $this->schoolUniqueRule('code', $subjectId, $schoolId);
        }

        return $rules;
    }

    /**
     * Get validation rules for subject kind.
     *
     * @return array<int, Enum|string>
     */
    protected function subjectKindRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            Rule::enum(SubjectKind::class),
        ];
    }

    /**
     * Get validation rules for subject lifecycle status (active or inactive).
     *
     * @return array<int, Enum|string>
     */
    protected function subjectStatusRules(bool $allowInactive = false): array
    {
        $rule = Rule::enum(SubjectStatus::class);

        if (! $allowInactive) {
            $rule->except([SubjectStatus::Inactive]);
        }

        return [
            'bail',
            'required',
            'string',
            $rule,
        ];
    }

    /**
     * Get shared validation error messages for subject inputs.
     *
     * @return array<string, string>
     */
    protected function subjectValidationMessages(): array
    {
        return [
            'name.required' => __('The subject name is required.'),
            'name.max' => __('The subject name may not exceed 60 characters.'),
            'name.regex' => __('The subject name contains characters that are not allowed.'),
            'name.unique' => __('The subject name has already been taken.'),
            'code.max' => __('The subject code may not exceed 20 characters.'),
            'code.regex' => __('The subject code contains characters that are not allowed.'),
            'code.unique' => __('The subject code has already been taken.'),
            'kind.required' => __('Select a subject category.'),
        ];
    }

    /**
     * Get localized attribute labels for subject validation messages.
     *
     * @return array<string, string>
     */
    protected function subjectValidationAttributes(): array
    {
        return [
            'name' => __('subject name'),
            'code' => __('subject code'),
            'kind' => __('category'),
            'status' => __('status'),
        ];
    }

    /**
     * Build a tenant-scoped unique rule for the given subject column.
     */
    private function schoolUniqueRule(string $column, ?string $subjectId = null, ?string $schoolId = null): Unique
    {
        $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();

        $uniqueRule = Rule::unique(Subject::class, $column)
            ->where(static fn ($query) => $query->where('school_id', $resolvedSchoolId));

        if ($subjectId !== null) {
            $uniqueRule->ignore($subjectId);
        }

        return $uniqueRule;
    }
}
