<?php

namespace App\Concerns;

use App\Enums\SchoolPermission;
use App\Http\Middleware\SetCurrentSchool;
use App\Models\User;
use App\Tenant\CurrentSchool;

trait AuthorizesSchoolPermissions
{
    /**
     * Determine whether the user holds a permission for the currently scoped school.
     *
     * Active-membership enforcement is owned by the calling boundary: HTTP routes pass through
     * {@see SetCurrentSchool}, and write Actions re-verify active membership
     * inside a row lock via `InteractsWithTenantActions::authorizeLockedActor()`. Do not call
     * policies outside those boundaries (e.g. in jobs or console commands) without verifying active
     * membership for the target school first.
     */
    protected function canForCurrentSchool(User $user, SchoolPermission $permission): bool
    {
        $schoolId = CurrentSchool::id();

        return $schoolId !== null
            && getPermissionsTeamId() === $schoolId
            && $user->checkPermissionTo($permission->value);
    }

    /**
     * Determine whether the user holds a permission for a specific record in the current school.
     */
    protected function canForSchoolRecord(User $user, SchoolPermission $permission, string $recordSchoolId): bool
    {
        return $recordSchoolId === CurrentSchool::id()
            && $this->canForCurrentSchool($user, $permission);
    }
}
