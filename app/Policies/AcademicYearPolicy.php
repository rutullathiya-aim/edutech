<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\AcademicYear;
use App\Models\User;

/**
 * Authorize viewing, creating, updating, and promoting academic years under strict tenant isolation.
 */
class AcademicYearPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view academic years for the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::AcademicYearsView);
    }

    /**
     * Determine whether the user may manage academic years in the current school at all.
     *
     * Checked before resolving a record ID so unauthorized actors get 403 before any 404.
     */
    public function manageAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::AcademicYearsManage);
    }

    /**
     * Determine whether the user can create academic years in the current school.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::AcademicYearsManage);
    }

    /**
     * Determine whether the user can update a specific academic year.
     */
    public function update(User $user, AcademicYear $academicYear): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::AcademicYearsManage, $academicYear->school_id);
    }

    /**
     * Determine whether the user can mark an academic year, or any year of the current school, as current.
     */
    public function makeCurrent(User $user, ?AcademicYear $academicYear = null): bool
    {
        return $academicYear instanceof AcademicYear
            ? $this->canForSchoolRecord($user, SchoolPermission::AcademicYearsManage, $academicYear->school_id)
            : $this->canForCurrentSchool($user, SchoolPermission::AcademicYearsManage);
    }

    /**
     * Determine whether the user can reopen a closed academic year, or any year of the current school.
     */
    public function reopen(User $user, ?AcademicYear $academicYear = null): bool
    {
        return $academicYear instanceof AcademicYear
            ? $this->canForSchoolRecord($user, SchoolPermission::AcademicYearsReopen, $academicYear->school_id)
            : $this->canForCurrentSchool($user, SchoolPermission::AcademicYearsReopen);
    }
}
