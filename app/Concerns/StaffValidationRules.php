<?php

namespace App\Concerns;

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\IndianDate;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Unique;
use InvalidArgumentException;

trait StaffValidationRules
{
    /**
     * Get the validation rules used to validate staff memberships within the current school.
     *
     * Invitations always create active staff, so status is validated only for updates.
     *
     * @param  list<SchoolRole>  $assignableRoles  Roles the acting user may assign; an empty list rejects every role.
     * @return array<string, array<int, Closure|Enum|Unique|ValidationRule|string>>
     */
    protected function staffRules(
        array $assignableRoles,
        bool $isCreating = false,
        bool $allowDisabled = true,
    ): array {
        $rules = [
            'role' => $this->staffRoleRules($assignableRoles),
        ];

        if ($isCreating) {
            $rules['name'] = $this->staffNameRules();
            $rules['email'] = $this->staffEmailRules();
            $rules['joined_at'] = $this->staffJoinedAtRules(required: false);
        } else {
            $rules['status'] = $this->staffStatusRules($allowDisabled);
        }

        return $rules;
    }

    /**
     * Get validation rules for staff name (required when creating).
     *
     * Blocks ASCII/Unicode control characters, zero-width space, BOM, and BiDi overrides
     * while preserving Indic ZWJ/ZWNJ joiners used in Indian scripts.
     *
     * @return array<int, string>
     */
    protected function staffNameRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            'max:255',
            'regex:'.User::SAFE_NAME_REGEX,
        ];
    }

    /**
     * Get validation rules for staff email (required when creating; tenant uniqueness is checked with row locks).
     *
     * @return array<int, string>
     */
    protected function staffEmailRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            'max:255',
            'email:rfc,filter,spoof',
        ];
    }

    /**
     * Get validation rules for staff role.
     *
     * @param  list<SchoolRole>  $assignableRoles  Roles the acting user may assign; an empty list rejects every role.
     * @return array<int, Closure|Enum|string>
     */
    protected function staffRoleRules(array $assignableRoles): array
    {
        $roleRule = $assignableRoles === []
            ? static function (string $attribute, mixed $value, Closure $fail): void {
                $fail(__('You are not allowed to assign the selected role.'));
            }
        : Rule::enum(SchoolRole::class)->only($assignableRoles);

        return [
            'bail',
            'required',
            'string',
            $roleRule,
        ];
    }

    /**
     * Get validation rules for staff membership status.
     *
     * @return array<int, Enum|string>
     */
    protected function staffStatusRules(bool $allowDisabled = true): array
    {
        $rule = Rule::enum(MembershipStatus::class);

        if (! $allowDisabled) {
            $rule->only([MembershipStatus::Active]);
        }

        return [
            'bail',
            'required',
            'string',
            $rule,
        ];
    }

    /**
     * Get validation rules for a school staff code.
     *
     * @return array<int, Unique|string>
     *
     * @throws InvalidArgumentException
     */
    protected function staffCodeRules(string $schoolId, ?string $ignoreStaffProfileId = null): array
    {
        if (trim($schoolId) === '') {
            throw new InvalidArgumentException('A school ID is required to validate staff code uniqueness.');
        }

        $uniqueRule = Rule::unique(StaffProfile::class, 'staff_code')
            ->where(static fn ($query) => $query->where('school_id', $schoolId));

        if ($ignoreStaffProfileId !== null) {
            $uniqueRule->ignore($ignoreStaffProfileId);
        }

        return [
            'bail',
            'required',
            'string',
            'max:30',
            'regex:/^[A-Za-z0-9][A-Za-z0-9\-_\/ ]{0,29}\z/',
            $uniqueRule,
        ];
    }

    /**
     * Get validation rules for staff joining date (optional when inviting, where a blank date means the acceptance date).
     *
     * @return array<int, string>
     */
    protected function staffJoinedAtRules(bool $required = true): array
    {
        return [
            'bail',
            $required ? 'required' : 'nullable',
            'string',
            'date_format:Y-m-d',
            'after_or_equal:1900-01-01',
            'before_or_equal:'.IndianDate::today()->toDateString(),
        ];
    }

    /**
     * Get validation rules for the optional staff qualification, which may not start like a spreadsheet formula.
     *
     * @return array<int, string>
     */
    protected function staffQualificationRules(): array
    {
        return ['bail', 'nullable', 'string', 'max:150', 'not_regex:/^[=@]/'];
    }

    /**
     * Get shared validation error messages for staff membership inputs.
     *
     * @return array<string, string>
     */
    protected function staffValidationMessages(): array
    {
        return [
            'name.required' => __('The staff member name is required.'),
            'name.max' => __('The staff member name may not exceed :max characters.'),
            'email.required' => __('The email address is required.'),
            'email.email' => __('The email address must be a valid email.'),
            'email.max' => __('The email address may not exceed :max characters.'),
            'qualification.not_regex' => __('Value cannot start with = or @.'),
        ];
    }

    /**
     * Get localized attribute labels for staff membership validation messages.
     *
     * @return array<string, string>
     */
    protected function staffValidationAttributes(): array
    {
        return [
            'name' => __('full name'),
            'email' => __('email address'),
            'role' => __('role'),
            'status' => __('status'),
            'staff_code' => __('staff ID'),
            'joined_at' => __('date of joining'),
            'qualification' => __('qualification'),
        ];
    }
}
