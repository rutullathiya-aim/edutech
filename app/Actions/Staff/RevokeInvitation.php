<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithInvitationAuditAndMail;
use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Invitation;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\TenantPermissions;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class RevokeInvitation
{
    use InteractsWithInvitationAuditAndMail, InteractsWithStaffActions;

    /**
     * Revoke an open staff invitation and record an audit entry (idempotent if already revoked by an authorized manager).
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Invitation>
     */
    public function handle(User $actor, Invitation $invitation): Invitation
    {
        $school = CurrentSchool::getOrFail();

        return TenantPermissions::runForSchool(
            $school->id,
            [$actor],
            function () use ($school, $actor, $invitation): Invitation {
                // Enforce StaffManage (403) in the active school before checking tenant ownership (404) to prevent ID enumeration.
                $this->authorizeForSchool($actor, $school->id, 'manageAny', Invitation::class);

                if ($invitation->school_id !== $school->id) {
                    throw (new ModelNotFoundException)->setModel(Invitation::class, [$invitation->id]);
                }

                if ($invitation->guardian_id !== null || ! $invitation->role->isStaff()) {
                    throw (new ModelNotFoundException)->setModel(Invitation::class, [$invitation->id]);
                }

                return $this->transactionWithBackoff(function () use ($school, $actor, $invitation): Invitation {
                    $lockedSchool = $this->lockSchool($school->id);

                    $lockedInvitation = Invitation::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $lockedSchool->id)
                        ->forStaff()
                        ->whereKey($invitation->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedInvitation->isRevoked()) {
                        $this->authorizeLockedActor($actor, $lockedSchool->id, 'manageAny', Invitation::class);
                        $actorRole = $actor->staffRoleForSchool($lockedSchool->id);

                        if ($actorRole === null || ! $actorRole->canManage($lockedInvitation->role)) {
                            throw new AuthorizationException(__('This action is unauthorized.'));
                        }

                        return $lockedInvitation;
                    }

                    $this->authorizeLockedActor($actor, $lockedSchool->id, 'revoke', $lockedInvitation);

                    $lockedInvitation->revoke();

                    $this->logInvitationActivity(
                        invitation: $lockedInvitation,
                        actor: $actor,
                        event: 'invitation_revoked',
                        description: 'Staff invitation revoked',
                    );

                    return $lockedInvitation;
                });
            },
        );
    }
}
