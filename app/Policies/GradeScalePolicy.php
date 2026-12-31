<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\GradeScale;
use App\Models\User;

/**
 * Authorize viewing and changing the school's grade scales.
 */
class GradeScalePolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can see the school's grade scales.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsView)
            || $this->canForCurrentSchool($user, SchoolPermission::ExamsManage);
    }

    /**
     * Determine whether the user may change grade scales in the current school at all.
     *
     * Checked before resolving a record ID so unauthorized actors get 403 before any 404.
     */
    public function manageAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsManage);
    }

    /**
     * Determine whether the user can add grade scales.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ExamsManage);
    }

    /**
     * Determine whether the user can change a specific grade scale.
     */
    public function update(User $user, GradeScale $gradeScale): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::ExamsManage, $gradeScale->school_id);
    }

    /**
     * Determine whether the user can delete a specific grade scale.
     */
    public function delete(User $user, GradeScale $gradeScale): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::ExamsManage, $gradeScale->school_id);
    }
}
