<?php

namespace App\Actions\Guardians;

use App\Actions\Guardians\Concerns\InteractsWithGuardianInvitations;
use App\Enums\SchoolRole;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class RevokeGuardianInvitation
{
    use InteractsWithGuardianInvitations;

    /**
     * Revoke an open guardian invitation in the current school and record an audit entry.
     *
     * @throws ModelNotFoundException<Invitation>
     * @throws ModelNotFoundException<Guardian>
     * @throws ValidationException
     */
    public function handle(User $actor, Invitation $invitation): Invitation
    {
        $school = CurrentSchool::getOrFail();

        if ($invitation->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Invitation::class, [$invitation->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'create', Guardian::class);

        if ($invitation->role !== SchoolRole::Parent || $invitation->guardian_id === null) {
            throw (new ModelNotFoundException)->setModel(Invitation::class, [$invitation->id]);
        }

        $guardianId = $invitation->guardian_id;

        return $this->transactionWithBackoff(function () use ($actor, $school, $guardianId, $invitation): Invitation {
            ['school' => $lockedSchool, 'guardian' => $lockedGuardian] = $this->lockAndAuthorizeGuardian(
                $actor,
                $school->id,
                $guardianId,
            );

            $lockedInvitation = $this->lockGuardianInvitation($lockedSchool->id, $lockedGuardian->id, $invitation->id);

            if ($lockedInvitation->isAccepted()) {
                throw ValidationException::withMessages([
                    'invitation' => __('Cannot revoke an invitation that has already been accepted.'),
                ]);
            }

            if ($lockedInvitation->isRevoked()) {
                return $lockedInvitation;
            }

            $this->revokeGuardianInvitationWithAudit($actor, $lockedInvitation, 'guardian_invitation_revoked');

            return $lockedInvitation;
        });
    }
}
