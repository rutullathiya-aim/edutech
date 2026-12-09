<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithInvitationAuditAndMail;
use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Models\Invitation;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class RevokeInvitation
{
    use InteractsWithInvitationAuditAndMail, InteractsWithStaffActions;

    /**
     * Revoke an open staff invitation and record an audit entry.
     *
     * @throws ModelNotFoundException<Invitation>
     */
    public function handle(User $actor, Invitation $invitation): Invitation
    {
        $school = CurrentSchool::getOrFail();

        if ($invitation->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Invitation::class, [$invitation->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'revoke', $invitation);

        return $this->transactionWithBackoff(function () use ($school, $actor, $invitation): Invitation {
            $lockedSchool = $this->lockSchool($school->id);

            $lockedInvitation = Invitation::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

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
    }
}
