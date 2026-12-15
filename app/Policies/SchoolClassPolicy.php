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
     * Determine whether the user can view a specific class.
     */
    public function view(User $user, SchoolClass $schoolClass): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::ClassesView, $schoolClass->school_id);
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

    /**
     * Classes are marked inactive rather than deleted to preserve historical references.
     */
    public function delete(User $user, SchoolClass $schoolClass): bool
    {
        return false;
    }

    /**
     * Classes cannot be permanently deleted.
     */
    public function forceDelete(User $user, SchoolClass $schoolClass): bool
    {
        return false;
    }
}
