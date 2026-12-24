<?php

namespace App\Livewire\Forms;

use App\Actions\Staff\Concerns\ValidatesStaffPayload;
use App\Concerns\AppliesActionValidation;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\StaffProfile;
use Livewire\Form;
use LogicException;

/**
 * Livewire form state and payload builder for inviting and updating staff memberships.
 *
 * @phpstan-import-type StaffInput from ValidatesStaffPayload
 */
class StaffForm extends Form
{
    use AppliesActionValidation;

    /** Staff member's full name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Staff member's email address. Not locked because it is bound with wire:model. */
    public mixed $email = '';

    /** Staff role value. Not locked because it is bound with wire:model. */
    public mixed $role = '';

    /** School staff code (e.g. STF-0001). Not locked because it is bound with wire:model. */
    public mixed $staff_code = '';

    /** Date of joining (YYYY-MM-DD). Not locked because it is bound with wire:model. */
    public mixed $joined_at = '';

    /** Staff profile lifecycle status. Not locked because it is bound with wire:model. */
    public mixed $status = MembershipStatus::Active->value;

    /**
     * Populate the form fields from an existing staff membership and its staff profile.
     *
     * Callers reset the form first; see StaffFormModal::openEditModal().
     */
    public function fillFromMembership(Membership $membership): void
    {
        $staffProfile = $membership->staffProfile;

        if (! $staffProfile instanceof StaffProfile) {
            throw new LogicException('Cannot populate staff form without a staff profile.');
        }

        $this->name = $membership->user->name;
        $this->email = $membership->user->email ?? '';
        $staffRole = $membership->staffRole();
        $this->role = $staffRole instanceof SchoolRole ? $staffRole->value : '';
        $this->staff_code = $staffProfile->staff_code;
        $this->joined_at = $staffProfile->joined_at->toDateString();
        $this->status = $membership->isEffectivelyActiveStaff()
            ? MembershipStatus::Active->value
            : MembershipStatus::Disabled->value;
    }

    /**
     * Build the raw payload for creating a new staff invitation (invitations always create active staff).
     *
     * @return StaffInput
     */
    public function createPayload(): array
    {
        return [
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
        ];
    }

    /**
     * Build the raw payload for updating an existing staff membership without unused invite fields.
     *
     * @return StaffInput
     */
    public function updatePayload(string $expectedVersion): array
    {
        return [
            'role' => $this->role,
            'staff_code' => $this->staff_code,
            'joined_at' => $this->joined_at,
            'status' => $this->status,
            'expected_version' => $expectedVersion,
        ];
    }

    /**
     * Reset all form properties and validation errors back to defaults.
     */
    public function resetState(): void
    {
        $this->reset();
        $this->resetValidation();
    }
}
