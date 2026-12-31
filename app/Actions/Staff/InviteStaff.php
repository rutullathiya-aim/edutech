<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithInvitationAuditAndMail;
use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Actions\Staff\Concerns\ValidatesStaffPayload;
use App\Enums\SchoolRole;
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

/**
 * Canonical action for inviting a new staff member to the active school.
 *
 * @phpstan-import-type StaffInput from ValidatesStaffPayload
 */
class InviteStaff
{
    use InteractsWithInvitationAuditAndMail, InteractsWithStaffActions, ValidatesStaffPayload;

    /**
     * Validate an untrusted payload array (e.g. from Livewire), lock, persist, audit, and notify a staff invitation.
     *
     * @param  StaffInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|User>
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): Invitation
    {
        $school = CurrentSchool::getOrFail();

        return TenantPermissions::runForSchool(
            $school->id,
            [$actor],
            function () use ($actor, $school, $input): Invitation {
                $this->authorizeForSchool($actor, $school->id, 'create', Invitation::class);

                $actorStaffRole = $actor->staffRoleForSchool($school->id);
                $assignableRoles = $actorStaffRole !== null ? SchoolRole::assignableBy($actorStaffRole) : [];

                // Validate syntax and initial role permissions before acquiring the school row lock.
                $validated = $this->validateCreateStaffPayload($input, $assignableRoles);
                $normalizedName = $validated['name'];
                $normalizedEmail = $validated['email'];
                $targetRole = $validated['role'];
                $joinedAt = $validated['joined_at'];

                /** @var array{invitation: Invitation, sent_at: CarbonImmutable} $result */
                $result = $this->transactionWithBackoff(function () use (
                    $school,
                    $actor,
                    $normalizedName,
                    $normalizedEmail,
                    $targetRole,
                    $joinedAt,
                ): array {
                    // Canonical lock order: school -> invitation -> user -> membership(s) -> staff profile.
                    $lockedSchool = $this->lockSchool($school->id);

                    $openInvitations = Invitation::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $lockedSchool->id)
                        ->open()
                        ->where('email', $normalizedEmail)
                        ->lockForUpdate()
                        ->get();

                    $existingTargetUser = $this->lockExistingUserForStaffInvite($normalizedEmail);

                    ['target' => $existingTargetMembership] = $this->lockActorAndTargetMemberships(
                        $actor,
                        $lockedSchool->id,
                        $existingTargetUser?->id,
                    );

                    $this->authorizeForSchool($actor, $lockedSchool->id, 'create', Invitation::class);

                    $lockedActorRole = $actor->staffRoleForSchool($lockedSchool->id);

                    if ($lockedActorRole === null || ! in_array($targetRole, SchoolRole::assignableBy($lockedActorRole), true)) {
                        throw ValidationException::withMessages([
                            'role' => __('You are not allowed to assign the selected role.'),
                        ]);
                    }

                    $this->ensureTargetUserEligibleForStaffInvite($lockedSchool->id, $existingTargetUser, $existingTargetMembership);

                    foreach ($openInvitations as $openInvitation) {
                        if ($openInvitation->guardian_id !== null || $openInvitation->role === SchoolRole::Parent) {
                            throw ValidationException::withMessages([
                                'email' => __('An open Parent portal invitation already exists for this email. Complete or revoke it first.'),
                            ]);
                        }

                        if (! $lockedActorRole->canManage($openInvitation->role)) {
                            throw ValidationException::withMessages([
                                'email' => __('An open invitation for a higher or equal role already exists for this email.'),
                            ]);
                        }

                        if ($openInvitation->isPending()) {
                            throw ValidationException::withMessages([
                                'email' => __('Already invited. Resend?'),
                            ]);
                        }
                    }

                    $now = CarbonImmutable::now();

                    $this->ensureDailyStaffSendLimitNotReached(
                        $lockedSchool->id,
                        'email',
                        $now,
                        checkCreateLimit: true,
                    );
                    $this->ensureRecipientDailySendLimitNotReached(
                        $lockedSchool->id,
                        $normalizedEmail,
                        $now,
                        'email',
                    );

                    foreach ($openInvitations as $expiredInvitation) {
                        $expiredInvitation->revoke();

                        $this->logInvitationActivity(
                            invitation: $expiredInvitation,
                            actor: $actor,
                            event: 'invitation_revoked',
                            description: 'Expired staff invitation revoked during re-invite',
                            extraProperties: ['reason' => 'replaced_expired_invitation'],
                        );
                    }

                    $expiryDays = (int) config('invitations.expiry_days', 7);

                    [$invitation, $rawToken] = Invitation::createWithToken([
                        'school_id' => $lockedSchool->id,
                        'name' => $normalizedName,
                        'email' => $normalizedEmail,
                        'role' => $targetRole,
                        'invited_by' => $actor->id,
                        'last_sent_at' => $now,
                        'expires_at' => $now->addDays($expiryDays),
                        'staff_joined_at' => $joinedAt,
                    ]);

                    $this->recordDailyStaffSend($lockedSchool->id, $now, isCreate: true);

                    $this->logInvitationActivity(
                        invitation: $invitation,
                        actor: $actor,
                        event: 'invitation_created',
                        description: 'Staff invitation created',
                    );

                    $this->dispatchInvitationMailAfterCommit($lockedSchool, $actor, $invitation, $rawToken);

                    return [
                        'invitation' => $invitation,
                        'sent_at' => $now,
                    ];
                });

                // Hit the cache rate limiter only after the transaction commits so rollbacks/deadlock retries never burn quota.
                $this->recordRecipientDailySend($school->id, $normalizedEmail, $result['sent_at']);

                return $result['invitation'];
            },
        );
    }
}
