<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\FeeStructureLine;
use App\Models\User;

class FeeStructureLinePolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view fee structure lines in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view a specific fee structure line.
     */
    public function view(User $user, FeeStructureLine $feeStructureLine): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $feeStructureLine->school_id);
    }

    /**
     * Determine whether the user can save or replace a grade's fee structure.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesManage);
    }

    /**
     * Determine whether the user can modify a specific fee structure line.
     */
    public function update(User $user, FeeStructureLine $feeStructureLine): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $feeStructureLine->school_id);
    }

    /**
     * Determine whether the user can delete a specific fee structure line.
     */
    public function delete(User $user, FeeStructureLine $feeStructureLine): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $feeStructureLine->school_id);
    }
}
