<?php

namespace App\Actions\Guardians;

use App\Actions\Guardians\Concerns\InteractsWithGuardianInvitations;
use App\Enums\SchoolRole;
use App\Models\Guardian;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class UnlinkGuardianAccount
{
    use InteractsWithGuardianInvitations;

    /**
     * Unlink a guardian's portal account, revoke any open invitations, and disable a parent-only membership.
     *
     * @throws ModelNotFoundException<Guardian>
     */
    public function handle(User $actor, Guardian $guardian): ?Membership
    {
        $school = CurrentSchool::getOrFail();

        if ($guardian->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardian->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $guardian);

        return $this->transactionWithBackoff(function () use ($actor, $school, $guardian): ?Membership {
            $lockedSchool = $this->lockSchool($school->id);

            $lockedGuardian = Guardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereKey($guardian->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $lockedSchool->id, 'update', $lockedGuardian);

            return $this->unlinkLockedGuardian($actor, $lockedSchool->id, $lockedGuardian);
        });
    }

    /**
     * Revoke open guardian invitations and unlink any attached user/parent role for an already-locked guardian.
     *
     * Must be called inside an open database transaction where School and Guardian are already locked.
     */
    public function unlinkLockedGuardian(User $actor, string $schoolId, Guardian $lockedGuardian): ?Membership
    {
        $revokedCount = $this->revokeOpenInvitations($actor, $schoolId, $lockedGuardian);

        $userId = $lockedGuardian->user_id;

        if ($userId === null) {
            return null;
        }

        $targetUser = User::query()
            ->whereKey($userId)
            ->lockForUpdate()
            ->first();

        if (! $targetUser instanceof User) {
            $lockedGuardian->user_id = null;
            $lockedGuardian->save();

            return null;
        }

        $lockedMembership = Membership::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('user_id', $targetUser->id)
            ->lockForUpdate()
            ->first();

        $lockedGuardian->user_id = null;
        $lockedGuardian->save();

        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($schoolId);

        try {
            $targetUser->unsetRelation('roles')->unsetRelation('permissions');
            $targetUser->load('roles');

            if ($targetUser->hasRole(SchoolRole::Parent->value)) {
                $targetUser->removeRole(SchoolRole::Parent->value);
            }

            $targetUser->unsetRelation('roles')->unsetRelation('permissions');
            $targetUser->load('roles');
            $remainingRoles = $targetUser->rolesForSchool($schoolId);
        } finally {
            setPermissionsTeamId($previousTeamId);
            $targetUser->unsetRelation('roles')->unsetRelation('permissions');
        }

        $membershipDisabled = false;

        if ($lockedMembership instanceof Membership && $remainingRoles === [] && $lockedMembership->isActive()) {
            $lockedMembership->disable();
            $membershipDisabled = true;
        }

        activity('guardian')
            ->causedBy($actor)
            ->performedOn($lockedGuardian)
            ->event('guardian_account_unlinked')
            ->withProperties([
                'guardian_id' => $lockedGuardian->id,
                'unlinked_user_id' => $targetUser->id,
                'membership_id' => $lockedMembership?->id,
                'membership_disabled' => $membershipDisabled,
                'revoked_invitations' => $revokedCount,
                'actor_id' => $actor->id,
            ])
            ->log('Guardian portal account unlinked');

        return $lockedMembership instanceof Membership ? $lockedMembership->refresh() : null;
    }

    /**
     * Lock and revoke all open invitations for a locked guardian in the given school.
     */
    public function revokeOpenInvitations(
        User $actor,
        string $schoolId,
        Guardian $lockedGuardian,
        string $reason = 'guardian_unlinked',
    ): int {
        return $this->revokeOpenGuardianInvitations($actor, $schoolId, $lockedGuardian, $reason);
    }
}
