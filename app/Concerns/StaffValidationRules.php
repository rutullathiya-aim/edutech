<?php

namespace App\Concerns;

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Illuminate\Validation\Rule;

trait StaffValidationRules
{
    /**
     * Get the validation rules used to validate staff memberships within the current school.
     *
     * @param  list<SchoolRole>|null  $assignableRoles
     * @return array<string, array<int, mixed>>
     */
    protected function staffRules(
        bool $isCreating = false,
        bool $allowDisabled = true,
        ?array $assignableRoles = null,
        ?string $schoolId = null,
    ): array {
        $rules = [
            'role' => $this->staffRoleRules($assignableRoles, $schoolId),
            'status' => $this->staffStatusRules($allowDisabled),
        ];

        if ($isCreating) {
            $rules['name'] = $this->staffNameRules();
            $rules['email'] = $this->staffEmailRules();
        }

        return $rules;
    }

    /**
     * Get validation rules for staff name (required when creating).
     *
     * @return array<int, mixed>
     */
    protected function staffNameRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            'max:100',
        ];
    }

    /**
     * Get validation rules for staff email (required when creating; tenant uniqueness is checked with row locks).
     *
     * @return array<int, mixed>
     */
    protected function staffEmailRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            'email:rfc,filter,spoof',
            'max:255',
        ];
    }

    /**
     * Get validation rules for staff role.
     *
     * @param  list<SchoolRole>|null  $assignableRoles
     * @return array<int, mixed>
     */
    protected function staffRoleRules(?array $assignableRoles = null, ?string $schoolId = null): array
    {
        if ($assignableRoles === null) {
            $actor = auth()->user();
            $resolvedSchoolId = $schoolId ?? CurrentSchool::idOrFail();
            $assignableRoles = [];

            if ($actor instanceof User) {
                $actorRole = $actor->staffRoleForSchool($resolvedSchoolId);
                $assignableRoles = $actorRole !== null ? SchoolRole::assignableBy($actorRole) : [];
            }
        }

        return [
            'bail',
            'required',
            'string',
            Rule::enum(SchoolRole::class)->only($assignableRoles),
        ];
    }

    /**
     * Get validation rules for staff membership status.
     *
     * @return array<int, mixed>
     */
    protected function staffStatusRules(bool $allowDisabled = true): array
    {
        $rule = Rule::enum(MembershipStatus::class);

        if (! $allowDisabled) {
            $rule->except([MembershipStatus::Disabled]);
        }

        return [
            'required',
            'string',
            $rule,
        ];
    }

    /**
     * Get validation rules for a school staff code.
     *
     * @return array<int, mixed>
     */
    protected function staffCodeRules(string $schoolId, ?string $ignoreMembershipId = null): array
    {
        $uniqueRule = Rule::unique(Membership::class, 'staff_code')
            ->where(static fn ($query) => $query->where('school_id', $schoolId));

        if ($ignoreMembershipId !== null) {
            $uniqueRule->ignore($ignoreMembershipId);
        }

        return [
            'bail',
            'required',
            'string',
            'max:30',
            $uniqueRule,
        ];
    }

    /**
     * Get validation rules for staff joining date.
     *
     * @return array<int, mixed>
     */
    protected function staffJoinedAtRules(): array
    {
        return [
            'bail',
            'required',
            'date',
            'before_or_equal:'.IndianDate::today()->toDateString(),
        ];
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
            'name.max' => __('The staff member name may not exceed 100 characters.'),
            'email.required' => __('The email address is required.'),
            'email.email' => __('The email address must be a valid email.'),
            'email.max' => __('The email address may not exceed 255 characters.'),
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
        ];
    }
}
