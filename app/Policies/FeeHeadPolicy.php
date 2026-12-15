<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\FeeHead;
use App\Models\User;

class FeeHeadPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view fee heads in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view a specific fee head.
     */
    public function view(User $user, FeeHead $feeHead): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $feeHead->school_id);
    }

    /**
     * Determine whether the user can manage fee heads and setup screens.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesManage);
    }

    /**
     * Determine whether the user can update a specific fee head.
     */
    public function update(User $user, FeeHead $feeHead): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $feeHead->school_id);
    }

    /**
     * Determine whether the user can delete an unused fee head.
     */
    public function delete(User $user, FeeHead $feeHead): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $feeHead->school_id);
    }
}
