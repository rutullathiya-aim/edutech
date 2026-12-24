<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\EnrollmentConcession;
use App\Models\User;

class EnrollmentConcessionPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view student concession assignments in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view a specific student concession assignment.
     */
    public function view(User $user, EnrollmentConcession $enrollmentConcession): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $enrollmentConcession->school_id);
    }

    /**
     * Determine whether the user can assign concessions to students.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesManage);
    }

    /**
     * Determine whether the user can modify a student concession assignment.
     */
    public function update(User $user, EnrollmentConcession $enrollmentConcession): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $enrollmentConcession->school_id);
    }

    /**
     * Determine whether the user can remove a student concession assignment.
     */
    public function delete(User $user, EnrollmentConcession $enrollmentConcession): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $enrollmentConcession->school_id);
    }
}
