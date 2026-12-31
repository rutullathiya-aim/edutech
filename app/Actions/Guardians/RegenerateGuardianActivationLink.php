<?php

namespace App\Actions\Guardians;

use App\Actions\Guardians\Concerns\InteractsWithGuardianInvitations;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class RegenerateGuardianActivationLink
{
    use InteractsWithGuardianInvitations;

    /**
     * Revoke any open invitation for a mobile-only guardian (initial or single-school recovery) and issue a new link.
     *
     * @return array{invitation: Invitation, activation_url: string}
     *
     * @throws ModelNotFoundException<Guardian>
     * @throws ValidationException
     */
    public function handle(User $actor, Guardian $guardian): array
    {
        $school = CurrentSchool::getOrFail();

        if ($guardian->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardian->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $guardian);

        return $this->transactionWithBackoff(function () use ($actor, $school, $guardian): array {
            ['school' => $lockedSchool, 'guardian' => $lockedGuardian] = $this->lockAndAuthorizeGuardian(
                $actor,
                $school->id,
                $guardian->id,
            );

            $this->ensureGuardianHasLinkedStudent($lockedSchool->id, $lockedGuardian->id);

            $openInvitations = $this->lockOpenGuardianInvitations($lockedSchool->id, $lockedGuardian->id);

            $isRecovery = $lockedGuardian->user_id !== null;
            $linkedUserId = null;

            if ($isRecovery) {
                $linkedUser = $this->lockAndValidateLinkedUserForRecovery($lockedSchool->id, $lockedGuardian);
                $targetMobile = (string) $linkedUser->mobile;
                $linkedUserId = $linkedUser->id;
            } else {
                if ($lockedGuardian->email !== null) {
                    throw ValidationException::withMessages([
                        'guardian' => __('This guardian has an email address. Send or resend an email invitation instead.'),
                    ]);
                }

                if ($lockedGuardian->mobile === null) {
                    throw ValidationException::withMessages([
                        'guardian' => __('Add a mobile number before generating an activation link.'),
                    ]);
                }

                $targetMobile = $lockedGuardian->mobile;
            }

            $this->ensureWithinDailyInvitationLimit($lockedSchool->id, 'guardian');

            $this->revokeLockedGuardianInvitations($actor, $openInvitations, 'guardian_activation_link_regenerated');

            $extraProperties = ['regenerated' => true];

            if ($linkedUserId !== null) {
                $extraProperties['linked_user_id'] = $linkedUserId;
            }

            [$invitation, $rawToken] = $this->createGuardianInvitationWithAudit(
                school: $lockedSchool,
                actor: $actor,
                guardian: $lockedGuardian,
                email: null,
                mobile: $targetMobile,
                event: $isRecovery ? 'guardian_recovery_issued' : 'guardian_portal_invited',
                description: $isRecovery
                    ? 'Guardian portal recovery link regenerated'
                    : 'Guardian portal activation link regenerated',
                channel: 'link',
                isRecovery: $isRecovery,
                extraAuditProperties: $extraProperties,
            );

            return [
                'invitation' => $invitation,
                'activation_url' => $this->activationUrlForToken($rawToken),
            ];
        });
    }
}
