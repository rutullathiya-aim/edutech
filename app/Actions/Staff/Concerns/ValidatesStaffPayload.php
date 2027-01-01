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
 *     qualification?: mixed,
 *     status?: mixed,
 *     expected_version?: mixed,
 * }
 * @phpstan-type NormalizedStaffUpdate array{
 *     role: mixed,
 *     status: mixed,
 * }
 */
trait ValidatesStaffPayload
{
    use StaffValidationRules;

    /**
     * Normalize and validate fields for inviting a new staff member (invitations always create active staff).
     *
     * @param  StaffInput  $input
     * @param  list<SchoolRole>  $assignableRoles
     * @return array{name: string, email: string, role: SchoolRole, joined_at: string|null}
     *
     * @throws ValidationException
     */
    protected function validateCreateStaffPayload(
        array $input,
        array $assignableRoles,
    ): array {
        $payload = $this->normalizeInviteStaffInput($input);

        $rules = $this->staffRules(
            assignableRoles: $assignableRoles,
            isCreating: true,
        );

        /** @var array{name: string, email: string, role: string, joined_at: string|null} $validated */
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
            'joined_at' => $validated['joined_at'],
        ];
    }

    /**
     * Validate a pre-normalized update payload without normalizing the raw input twice.
     *
     * @param  NormalizedStaffUpdate  $payload
     * @param  list<SchoolRole>  $assignableRoles
     * @return array{role: SchoolRole, status: MembershipStatus}
     *
     * @throws ValidationException
     */
    protected function validateNormalizedUpdateStaffPayload(
        array $payload,
        array $assignableRoles,
        bool $allowDisabled = true,
    ): array {
        $rules = $this->staffRules(
            assignableRoles: $assignableRoles,
            allowDisabled: $allowDisabled,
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
     * Trim invitation inputs and lowercase the email so validation and storage see canonical values.
     *
     * Invitations always create active staff, so they carry no status. A blank joining date becomes null.
     *
     * @param  StaffInput  $input
     * @return array{name: mixed, email: mixed, role: mixed, joined_at: mixed}
     */
    protected function normalizeInviteStaffInput(array $input): array
    {
        $email = $this->trimStaffInput($input['email'] ?? null);
        $joinedAt = $this->trimStaffInput($input['joined_at'] ?? null);

        return [
            'name' => $this->trimStaffInput($input['name'] ?? null),
            'email' => is_string($email) ? Str::lower($email) : $email,
            'role' => $this->trimStaffInput($input['role'] ?? null),
            'joined_at' => $joinedAt === '' ? null : $joinedAt,
        ];
    }

    /**
     * Trim update inputs, defaulting a missing status to `$defaultStatus`.
     *
     * @param  StaffInput  $input
     * @return NormalizedStaffUpdate
     */
    protected function normalizeUpdateStaffInput(array $input, string $defaultStatus): array
    {
        return [
            'role' => $this->trimStaffInput($input['role'] ?? null),
            'status' => array_key_exists('status', $input) ? $this->trimStaffInput($input['status']) : $defaultStatus,
        ];
    }

    /**
     * Trim a string input, unwrapping a SchoolRole case to its value.
     */
    private function trimStaffInput(mixed $value): mixed
    {
        if ($value instanceof SchoolRole) {
            return $value->value;
        }

        return is_string($value) ? trim($value) : $value;
    }
}
