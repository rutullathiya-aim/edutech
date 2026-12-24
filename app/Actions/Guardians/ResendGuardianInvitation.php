<?php

namespace App\Actions\Guardians;

use App\Actions\Guardians\Concerns\InteractsWithGuardianInvitations;
use App\Enums\SchoolRole;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class ResendGuardianInvitation
{
    use InteractsWithGuardianInvitations;

    /**
     * Rotate an email-equipped guardian invitation token, extend expiry, and resend after commit.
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
                    'invitation' => __('This invitation has already been accepted.'),
                ]);
            }

            if ($lockedInvitation->isRevoked()) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation has been revoked. Send a new invitation instead.'),
                ]);
            }

            if ($lockedInvitation->email === null) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation has no email address. Regenerate the activation link instead.'),
                ]);
            }

            $cooldownSeconds = (int) config('invitations.resend_cooldown_seconds', 60);
            $now = CarbonImmutable::now();

            if ($lockedInvitation->last_sent_at !== null
                && $lockedInvitation->last_sent_at->gt($now->subSeconds($cooldownSeconds))) {
                throw ValidationException::withMessages([
                    'invitation' => $this->resendCooldownMessage($cooldownSeconds),
                ]);
            }

            $rawToken = Invitation::generateToken();
            $lockedInvitation->token_hash = Invitation::hashToken($rawToken);
            $lockedInvitation->expires_at = $now->addDays((int) config('invitations.expiry_days', 7));
            $lockedInvitation->last_sent_at = $now;
            $lockedInvitation->save();

            $this->logGuardianInvitationActivity(
                invitation: $lockedInvitation,
                actor: $actor,
                event: 'guardian_invitation_resent',
                description: 'Guardian invitation resent',
                extraProperties: [
                    'channel' => 'email',
                ],
            );

            $this->dispatchGuardianInvitationMailAfterCommit($lockedSchool, $lockedInvitation, $rawToken);

            return $lockedInvitation;
        });
    }
}
