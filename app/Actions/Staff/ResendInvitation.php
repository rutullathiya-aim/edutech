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
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class ResendInvitation
{
    use InteractsWithInvitationAuditAndMail, InteractsWithStaffActions;

    /**
     * Rotate the invitation token, extend its expiry, and resend after commit within cooldown and abuse caps.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Invitation>
     * @throws ValidationException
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

                /** @var array{invitation: Invitation, email: string, sent_at: CarbonImmutable} $result */
                $result = $this->transactionWithBackoff(function () use ($school, $actor, $invitation): array {
                    $lockedSchool = $this->lockSchool($school->id);

                    $lockedInvitation = Invitation::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $lockedSchool->id)
                        ->forStaff()
                        ->whereKey($invitation->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $existingUser = $lockedInvitation->email !== null && trim($lockedInvitation->email) !== ''
                        ? $this->lockExistingUserForStaffInvite($lockedInvitation->email)
                        : null;

                    ['target' => $existingMembership] = $this->lockActorAndTargetMemberships(
                        $actor,
                        $lockedSchool->id,
                        $existingUser?->id,
                    );

                    $this->authorizeForSchool($actor, $lockedSchool->id, 'resend', $lockedInvitation);

                    if ($lockedInvitation->email === null || trim($lockedInvitation->email) === '') {
                        throw ValidationException::withMessages([
                            'invitation' => __('This invitation has no email address and cannot be resent.'),
                        ]);
                    }

                    $normalizedEmail = trim($lockedInvitation->email);

                    $this->ensureTargetUserEligibleForStaffInvite($lockedSchool->id, $existingUser, $existingMembership, 'invitation');

                    $maxResends = (int) config('invitations.max_resends_per_invitation', 4);

                    if ($lockedInvitation->resend_count >= $maxResends) {
                        throw ValidationException::withMessages([
                            'invitation' => __('This invitation has reached the maximum of :max resends.', ['max' => $maxResends]),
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

                    $this->ensureDailyStaffSendLimitNotReached($lockedSchool->id, 'invitation', $now);
                    $this->ensureRecipientDailySendLimitNotReached($lockedSchool->id, $normalizedEmail, $now, 'invitation');

                    $rawToken = Invitation::generateToken();
                    $lockedInvitation->token_hash = Invitation::hashToken($rawToken);
                    $lockedInvitation->expires_at = $now->addDays((int) config('invitations.expiry_days', 7));
                    $lockedInvitation->last_sent_at = $now;
                    $lockedInvitation->resend_count = $lockedInvitation->resend_count + 1;
                    $lockedInvitation->save();

                    $this->recordDailyStaffSend($lockedSchool->id, $now);

                    $this->logInvitationActivity(
                        invitation: $lockedInvitation,
                        actor: $actor,
                        event: 'invitation_resent',
                        description: 'Staff invitation resent',
                    );

                    $this->dispatchInvitationMailAfterCommit($lockedSchool, $actor, $lockedInvitation, $rawToken);

                    return [
                        'invitation' => $lockedInvitation,
                        'email' => $normalizedEmail,
                        'sent_at' => $now,
                    ];
                });

                // Hit the cache rate limiter only after the transaction commits so rollbacks/deadlock retries never burn quota.
                $this->recordRecipientDailySend($school->id, $result['email'], $result['sent_at']);

                return $result['invitation'];
            },
        );
    }
}
