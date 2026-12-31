<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\FeeCharge;
use App\Models\User;

class FeeChargePolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view student fee ledgers and charges in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view a specific fee charge.
     */
    public function view(User $user, FeeCharge $feeCharge): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $feeCharge->school_id);
    }

    /**
     * Determine whether the user can raise student fee charges: generate bills, add manual charges and apply late fees.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesCharges);
    }

    /**
     * Determine whether the user can update a specific fee charge.
     */
    public function update(User $user, FeeCharge $feeCharge): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesCharges, $feeCharge->school_id);
    }

    /**
     * Determine whether the user can cancel or remove a fee charge.
     */
    public function delete(User $user, FeeCharge $feeCharge): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesCharges, $feeCharge->school_id);
    }
}
