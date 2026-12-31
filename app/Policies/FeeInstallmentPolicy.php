<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\FeeInstallment;
use App\Models\User;

class FeeInstallmentPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view fee instalments in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view a specific fee instalment.
     */
    public function view(User $user, FeeInstallment $feeInstallment): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $feeInstallment->school_id);
    }

    /**
     * Determine whether the user can create fee instalments.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesManage);
    }

    /**
     * Determine whether the user can update a specific fee instalment.
     */
    public function update(User $user, FeeInstallment $feeInstallment): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $feeInstallment->school_id);
    }

    /**
     * Determine whether the user can delete an unused fee instalment.
     */
    public function delete(User $user, FeeInstallment $feeInstallment): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $feeInstallment->school_id);
    }
}
