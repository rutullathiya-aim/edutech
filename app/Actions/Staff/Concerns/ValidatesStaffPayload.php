<?php

namespace App\Actions\Staff\Concerns;

use App\Concerns\StaffValidationRules;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Normalization and validation for creating and updating staff memberships.
 *
 * @phpstan-type StaffInput array{
 *     name?: mixed,
 *     email?: mixed,
 *     role?: mixed,
 *     staff_code?: mixed,
 *     joined_at?: mixed,
 *     status?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type NormalizedStaffInput array{
 *     name?: mixed,
 *     email?: mixed,
 *     role: mixed,
 *     status: mixed,
 * }
 */
trait ValidatesStaffPayload
{
    use StaffValidationRules;

    /**
     * Normalize and validate fields for inviting a new active staff member.
     *
     * @param  StaffInput  $input
     * @param  list<SchoolRole>|null  $assignableRoles
     * @return array{name: string, email: string, role: SchoolRole, status: MembershipStatus}
     *
     * @throws ValidationException
     */
    protected function validateCreateStaffPayload(
        array $input,
        ?array $assignableRoles = null,
        ?string $schoolId = null,
    ): array {
        $payload = $this->normalizeStaffInput(
            $input,
            isCreating: true,
            defaultStatus: MembershipStatus::Active->value,
        );

        $rules = $this->staffRules(
            isCreating: true,
            allowDisabled: false,
            assignableRoles: $assignableRoles,
            schoolId: $schoolId,
        );

        /** @var array{name: string, email: string, role: string, status: string} $validated */
        $validated = Validator::make(
            $payload,
            $rules,
            $this->staffValidationMessages(),
            $this->staffValidationAttributes(),
        )->validate();

        return [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => SchoolRole::from($validated['role']),
            'status' => MembershipStatus::from($validated['status']),
        ];
    }

    /**
     * Normalize and validate role and status fields when updating an existing staff membership.
     *
     * @param  StaffInput  $input
     * @param  list<SchoolRole>|null  $assignableRoles
     * @return array{role: SchoolRole, status: MembershipStatus}
     *
     * @throws ValidationException
     */
    protected function validateUpdateStaffPayload(
        array $input,
        ?array $assignableRoles = null,
        ?string $schoolId = null,
        bool $allowDisabled = true,
        string $defaultStatus = MembershipStatus::Active->value,
    ): array {
        return $this->validateNormalizedUpdateStaffPayload(
            $this->normalizeStaffInput($input, isCreating: false, defaultStatus: $defaultStatus),
            $assignableRoles,
            $schoolId,
            $allowDisabled,
        );
    }

    /**
     * Validate a pre-normalized update payload without normalizing the raw input twice.
     *
     * @param  NormalizedStaffInput  $payload
     * @param  list<SchoolRole>|null  $assignableRoles
     * @return array{role: SchoolRole, status: MembershipStatus}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedUpdateStaffPayload(
        array $payload,
        ?array $assignableRoles = null,
        ?string $schoolId = null,
        bool $allowDisabled = true,
    ): array {
        $rules = $this->staffRules(
            isCreating: false,
            allowDisabled: $allowDisabled,
            assignableRoles: $assignableRoles,
            schoolId: $schoolId,
        );

        /** @var array{role: string, status: string} $validated */
        $validated = Validator::make(
            $payload,
            $rules,
            $this->staffValidationMessages(),
            $this->staffValidationAttributes(),
        )->validate();

        return [
            'role' => SchoolRole::from($validated['role']),
            'status' => MembershipStatus::from($validated['status']),
        ];
    }

    /**
     * Validate only the status field so status-only transitions or disabled re-activation skip role hierarchy checks.
     *
     * @param  StaffInput  $input
     * @return array{status: MembershipStatus}
     *
     * @throws ValidationException
     */
    protected function validateStaffStatusOnly(
        array $input,
        bool $allowDisabled = true,
        string $defaultStatus = MembershipStatus::Active->value,
    ): array {
        $rawStatus = array_key_exists('status', $input) ? $input['status'] : $defaultStatus;
        $status = is_string($rawStatus) ? trim($rawStatus) : $rawStatus;

        return $this->validateNormalizedStaffStatus($status, $allowDisabled);
    }

    /**
     * Validate a pre-normalized status value so status-only updates avoid duplicate normalization.
     *
     * @return array{status: MembershipStatus}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedStaffStatus(mixed $status, bool $allowDisabled = true): array
    {
        $rules = [
            'status' => $this->staffStatusRules($allowDisabled),
        ];

        /** @var array{status: string} $validated */
        $validated = Validator::make(
            ['status' => $status],
            $rules,
            $this->staffValidationMessages(),
            $this->staffValidationAttributes(),
        )->validate();

        return [
            'status' => MembershipStatus::from($validated['status']),
        ];
    }

    /**
     * Trim scalar string inputs and lowercase email before validation so validation and storage see canonical values.
     *
     * @param  StaffInput  $input
     * @return NormalizedStaffInput
     */
    protected function normalizeStaffInput(
        array $input,
        bool $isCreating = false,
        string $defaultStatus = MembershipStatus::Active->value,
    ): array {
        $normalized = [];

        $fields = $isCreating ? ['name', 'email', 'role', 'status'] : ['role', 'status'];

        foreach ($fields as $field) {
            $value = $input[$field] ?? null;
            $trimmed = is_string($value) ? trim($value) : $value;
            $normalized[$field] = $field === 'email' && is_string($trimmed)
                ? Str::lower($trimmed)
                : $trimmed;
        }

        if (! array_key_exists('status', $input)) {
            $normalized['status'] = $defaultStatus;
        }

        /** @var NormalizedStaffInput $normalized */
        return $normalized;
    }
}
