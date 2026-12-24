<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\Subject;
use App\Models\User;

class SubjectPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view subjects for the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::SubjectsView);
    }

    /**
     * Determine whether the user can view a specific subject.
     */
    public function view(User $user, Subject $subject): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::SubjectsView, $subject->school_id);
    }

    /**
     * Determine whether the user can create subjects in the current school.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::SubjectsManage);
    }

    /**
     * Determine whether the user can update a specific subject.
     */
    public function update(User $user, Subject $subject): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::SubjectsManage, $subject->school_id);
    }

    /**
     * Subjects cannot be deleted once created; mark them inactive instead.
     */
    public function delete(User $user, Subject $subject): bool
    {
        return false;
    }

    /**
     * Subjects cannot be permanently deleted.
     */
    public function forceDelete(User $user, Subject $subject): bool
    {
        return false;
    }
}
