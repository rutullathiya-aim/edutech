<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\Section;
use App\Models\User;

/**
 * Authorize viewing and changing who teaches each subject to a section, using the section permissions.
 */
class TeachingAssignmentPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can see who teaches each subject in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::SectionsView);
    }

    /**
     * Determine whether the user may change subject teachers in the current school at all.
     *
     * Checked before resolving a record ID so unauthorized actors get 403 before any 404.
     */
    public function manageAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::SectionsManage);
    }

    /**
     * Determine whether the user can change the subject teachers of a specific section.
     */
    public function manageSection(User $user, Section $section): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::SectionsManage, $section->school_id);
    }
}
