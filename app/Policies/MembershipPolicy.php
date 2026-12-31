<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\StaffProfile;
use App\Models\User;

class MembershipPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view the school's staff directory.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::StaffView);
    }

    /**
     * Determine whether the user can view a specific staff membership.
     */
    public function view(User $user, Membership $membership): bool
    {
        if (! $this->canForSchoolRecord($user, SchoolPermission::StaffView, $membership->school_id)) {
            return false;
        }

        return $this->resolveStaffProfile($membership) instanceof StaffProfile;
    }

    /**
     * Determine whether the user may manage staff memberships in the current school at all.
     *
     * Checked before resolving a membership ID so unauthorized actors get 403 before any 404.
     */
    public function manageAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::StaffManage);
    }

    /**
     * Determine whether the user can change role, disable, or re-enable the target membership.
     */
    public function update(User $user, Membership $membership): bool
    {
        if (! $this->canForSchoolRecord($user, SchoolPermission::StaffManage, $membership->school_id)) {
            return false;
        }

        if ($membership->user_id === $user->id) {
            return false;
        }

        $actorRole = $user->staffRoleForSchool($membership->school_id);

        if ($actorRole === null) {
            return false;
        }

        $staffProfile = $this->resolveStaffProfile($membership);

        if (! $staffProfile instanceof StaffProfile) {
            return false;
        }

        if ($staffProfile->isDisabled()) {
            $targetRole = $staffProfile->displayRole();
        } else {
            // Resolving the live role only reads the user's roles relation, so the key is the only column needed.
            $targetUser = $membership->relationLoaded('user')
                ? $membership->user
                : User::query()->find($membership->user_id, ['id']);

            if (! $targetUser instanceof User) {
                return false;
            }

            $targetRole = $staffProfile->displayRole($targetUser);
        }

        return $targetRole !== null && $actorRole->canManage($targetRole);
    }

    /**
     * Determine whether the user can edit the membership's school employment details: staff ID, joining date, and qualification.
     *
     * Covers every membership the user may update, plus their own active staff profile, so an Owner, whom no other role
     * may manage, can still keep their own record correct. Changing their own role or status stays refused by update().
     */
    public function updateEmploymentDetails(User $user, Membership $membership): bool
    {
        if ($membership->user_id !== $user->id) {
            return $this->update($user, $membership);
        }

        if (! $this->canForSchoolRecord($user, SchoolPermission::StaffManage, $membership->school_id)) {
            return false;
        }

        return $this->resolveStaffProfile($membership)?->isActive() ?? false;
    }

    /**
     * Resolve the membership's school-scoped staff profile without mutating the model instance.
     */
    private function resolveStaffProfile(Membership $membership): ?StaffProfile
    {
        if ($membership->relationLoaded('staffProfile')) {
            return $membership->staffProfile;
        }

        return $membership->staffProfile()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $membership->school_id)
            ->first();
    }
}
