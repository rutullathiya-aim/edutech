<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\Invitation;
use App\Models\User;

class InvitationPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can create invitations in the current school.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::StaffManage);
    }

    /**
     * Determine whether the user may manage staff invitations in the current school at all.
     *
     * Checked before resolving an invitation ID so unauthorized actors get 403 before any 404.
     */
    public function manageAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::StaffManage);
    }

    /**
     * Determine whether the user can resend an open invitation.
     */
    public function resend(User $user, Invitation $invitation): bool
    {
        return $this->canManageOpenInvitation($user, $invitation);
    }

    /**
     * Determine whether the user can revoke an open invitation.
     */
    public function revoke(User $user, Invitation $invitation): bool
    {
        return $this->canManageOpenInvitation($user, $invitation);
    }

    /**
     * Check school boundary, permission, open state, and hierarchy for resend/revoke actions.
     */
    private function canManageOpenInvitation(User $user, Invitation $invitation): bool
    {
        if (! $this->canForSchoolRecord($user, SchoolPermission::StaffManage, $invitation->school_id)) {
            return false;
        }

        if ($invitation->guardian_id !== null || ! $invitation->role->isStaff()) {
            return false;
        }

        if ($invitation->isAccepted() || $invitation->isRevoked()) {
            return false;
        }

        $actorRole = $user->staffRoleForSchool($invitation->school_id);

        return $actorRole !== null && $actorRole->canManage($invitation->role);
    }
}
