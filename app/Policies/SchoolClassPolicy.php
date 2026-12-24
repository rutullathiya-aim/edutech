<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\SchoolClass;
use App\Models\User;

/**
 * Authorize viewing, creating, and updating school classes under strict tenant isolation.
 */
class SchoolClassPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view classes for the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ClassesView);
    }

    /**
     * Determine whether the user may manage classes in the current school at all.
     *
     * Checked before resolving a record ID so unauthorized actors get 403 before any 404.
     */
    public function manageAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ClassesManage);
    }

    /**
     * Determine whether the user can create classes in the current school.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::ClassesManage);
    }

    /**
     * Determine whether the user can update a specific class (including Active/Inactive status transitions).
     */
    public function update(User $user, SchoolClass $schoolClass): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::ClassesManage, $schoolClass->school_id);
    }
}
