<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\EnrollmentOptionalHead;
use App\Models\User;

class EnrollmentOptionalHeadPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view optional fee head assignments in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view a specific optional fee head assignment.
     */
    public function view(User $user, EnrollmentOptionalHead $enrollmentOptionalHead): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $enrollmentOptionalHead->school_id);
    }

    /**
     * Determine whether the user can assign optional fee heads to students.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesManage);
    }

    /**
     * Determine whether the user can update a student's optional fee head override.
     */
    public function update(User $user, EnrollmentOptionalHead $enrollmentOptionalHead): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $enrollmentOptionalHead->school_id);
    }

    /**
     * Determine whether the user can remove an optional fee head from a student.
     */
    public function delete(User $user, EnrollmentOptionalHead $enrollmentOptionalHead): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $enrollmentOptionalHead->school_id);
    }
}
