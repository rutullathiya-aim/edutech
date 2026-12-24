<?php

namespace App\Actions\Guardians;

use App\Actions\Guardians\Concerns\InteractsWithGuardianInvitations;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class InviteGuardianPortal
{
    use InteractsWithGuardianInvitations;

    /**
     * Issue an initial parent portal invitation (email or mobile link) or a single-school mobile recovery link.
     *
     * @return array{invitation: Invitation, activation_url: ?string, channel: string, is_recovery: bool}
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

            if ($lockedGuardian->user_id !== null) {
                $linkedUser = $this->lockAndValidateLinkedUserForRecovery($lockedSchool->id, $lockedGuardian);

                $this->ensureWithinDailyInvitationLimit($lockedSchool->id, 'guardian');

                $this->revokeLockedGuardianInvitations($actor, $openInvitations, 'guardian_recovery_superseded');

                [$invitation, $rawToken] = $this->createGuardianInvitationWithAudit(
                    school: $lockedSchool,
                    actor: $actor,
                    guardian: $lockedGuardian,
                    email: null,
                    mobile: $linkedUser->mobile,
                    event: 'guardian_recovery_issued',
                    description: 'Guardian portal recovery link issued',
                    channel: 'link',
                    isRecovery: true,
                    extraAuditProperties: ['linked_user_id' => $linkedUser->id],
                );

                return [
                    'invitation' => $invitation,
                    'activation_url' => $this->activationUrlForToken($rawToken),
                    'channel' => 'link',
                    'is_recovery' => true,
                ];
            }

            if ($lockedGuardian->email === null && $lockedGuardian->mobile === null) {
                throw ValidationException::withMessages([
                    'guardian' => __('Add an email address or mobile number before inviting this guardian.'),
                ]);
            }

            foreach ($openInvitations as $openInvitation) {
                if ($openInvitation->isPending()) {
                    throw ValidationException::withMessages([
                        'guardian' => __('Already invited. Resend or regenerate instead.'),
                    ]);
                }
            }

            if ($lockedGuardian->email !== null) {
                $conflictingEmailInvite = Invitation::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->where('email', $lockedGuardian->email)
                    ->open()
                    ->where(function ($query) use ($lockedGuardian): void {
                        $query->whereNull('guardian_id')
                            ->orWhere('guardian_id', '!=', $lockedGuardian->id);
                    })
                    ->lockForUpdate()
                    ->first();

                if ($conflictingEmailInvite instanceof Invitation) {
                    throw ValidationException::withMessages([
                        'guardian' => __('An open invitation already exists for this email address in this school.'),
                    ]);
                }
            }

            $this->ensureWithinDailyInvitationLimit($lockedSchool->id, 'guardian');

            $this->revokeLockedGuardianInvitations($actor, $openInvitations, 'guardian_invitation_expired_replaced');

            $channel = $lockedGuardian->email !== null ? 'email' : 'link';

            [$invitation, $rawToken] = $this->createGuardianInvitationWithAudit(
                school: $lockedSchool,
                actor: $actor,
                guardian: $lockedGuardian,
                email: $lockedGuardian->email,
                mobile: $lockedGuardian->mobile,
                event: 'guardian_portal_invited',
                description: $channel === 'email'
                    ? 'Guardian portal invitation sent by email'
                    : 'Guardian portal activation link created',
                channel: $channel,
                isRecovery: false,
            );

            if ($channel === 'email') {
                $this->dispatchGuardianInvitationMailAfterCommit($lockedSchool, $invitation, $rawToken);

                return [
                    'invitation' => $invitation,
                    'activation_url' => null,
                    'channel' => 'email',
                    'is_recovery' => false,
                ];
            }

            return [
                'invitation' => $invitation,
                'activation_url' => $this->activationUrlForToken($rawToken),
                'channel' => 'link',
                'is_recovery' => false,
            ];
        });
    }
}
