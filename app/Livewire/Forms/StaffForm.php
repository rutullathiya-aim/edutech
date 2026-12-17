<?php

namespace App\Livewire\Forms;

use App\Actions\Staff\Concerns\ValidatesStaffPayload;
use App\Concerns\AppliesActionValidation;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Support\IndianDate;
use Livewire\Form;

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

    /** Date of joining (YYYY-MM-DD in school timezone). Not locked because it is bound with wire:model. */
    public mixed $joined_at = '';

    /** Membership lifecycle status. Not locked because it is bound with wire:model.live. */
    public mixed $status = MembershipStatus::Active->value;

    /**
     * Populate the form fields from an existing membership.
     */
    public function fillFromMembership(Membership $membership): void
    {
        $this->resetState();
        $this->name = $membership->user->name;
        $this->email = $membership->user->email ?? '';
        $staffRole = $membership->staffRole();
        $this->role = $staffRole instanceof SchoolRole ? $staffRole->value : '';
        $this->staff_code = $membership->staff_code ?? '';
        $this->joined_at = $membership->joined_at->timezone(IndianDate::TIMEZONE)->format('Y-m-d');
        $this->status = $membership->status()->value;
    }

    /**
     * Build the raw payload for the staff actions while keeping types intact for server validation.
     *
     * @return StaffInput
     */
    public function payload(?string $expectedVersion = null, ?MembershipStatus $forcedStatus = null): array
    {
        $payload = [
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'status' => $forcedStatus instanceof MembershipStatus ? $forcedStatus->value : $this->status,
        ];

        if ($expectedVersion !== null) {
            $payload['expected_version'] = $expectedVersion;
            $payload['staff_code'] = $this->staff_code;
            $payload['joined_at'] = $this->joined_at;
        }

        return $payload;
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
