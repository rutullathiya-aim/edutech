<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithInvitationAuditAndMail;
use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Actions\Staff\Concerns\ValidatesStaffPayload;
use App\Enums\SchoolRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Create a new staff membership for the active school by sending an invitation.
 *
 * @phpstan-import-type StaffInput from ValidatesStaffPayload
 */
class CreateStaff
{
    use InteractsWithInvitationAuditAndMail, InteractsWithStaffActions, ValidatesStaffPayload;

    /**
     * Authorize, lock the school row, validate atomically, and create a new staff invitation.
     *
     * @param  StaffInput  $input
     */
    public function handle(User $actor, array $input): Invitation
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Membership::class);

        $invitation = $this->transactionWithBackoff(function () use ($actor, $school, $input): Invitation {
            $this->lockSchool($school->id);
            $this->authorizeLockedActor($actor, $school->id, 'create', Membership::class);

            $actorStaffRole = $actor->staffRoleForSchool($school->id);
            $assignableRoles = $actorStaffRole !== null ? SchoolRole::assignableBy($actorStaffRole) : [];

            $validated = $this->validateCreateStaffPayload($input, $assignableRoles, $school->id);
            $normalizedName = $validated['name'];
            $normalizedEmail = $validated['email'];
            $targetRole = $validated['role'];

            $existingUser = User::query()
                ->where('email', $normalizedEmail)
                ->lockForUpdate()
                ->first();

            if ($existingUser instanceof User) {
                $existingMembership = Membership::query()
                    ->where('school_id', $school->id)
                    ->where('user_id', $existingUser->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingMembership instanceof Membership) {
                    if ($existingMembership->isActive()) {
                        throw ValidationException::withMessages([
                            'email' => __('Already on your staff'),
                        ]);
                    }

                    throw ValidationException::withMessages([
                        'email' => __('This person was disabled. Re-enable them instead.'),
                    ]);
                }
            }

            $openInvitations = Invitation::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->open()
                ->where('email', $normalizedEmail)
                ->lockForUpdate()
                ->get();

            foreach ($openInvitations as $openInvitation) {
                if ($openInvitation->isPending()) {
                    throw ValidationException::withMessages([
                        'email' => __('Already invited. Resend?'),
                    ]);
                }
            }

            $dailyLimit = (int) config('invitations.daily_limit', 50);
            $sentTodayCount = Invitation::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('created_at', '>=', now(IndianDate::TIMEZONE)->startOfDay()->utc())
                ->count();

            if ($sentTodayCount >= $dailyLimit) {
                throw ValidationException::withMessages([
                    'email' => __('Daily invitation limit of :limit reached for this school.', ['limit' => $dailyLimit]),
                ]);
            }

            foreach ($openInvitations as $expiredInvitation) {
                $expiredInvitation->revoke();
            }

            [$invitation, $rawToken] = Invitation::createWithToken([
                'school_id' => $school->id,
                'name' => $normalizedName,
                'email' => $normalizedEmail,
                'role' => $targetRole,
                'invited_by' => $actor->id,
                'last_sent_at' => CarbonImmutable::now(),
                'send_count' => 1,
            ]);

            $this->logInvitationActivity(
                invitation: $invitation,
                actor: $actor,
                event: 'invitation_created',
                description: 'Staff invitation created',
            );

            $this->dispatchInvitationMailAfterCommit($school, $actor, $invitation, $rawToken);

            return $invitation;
        });

        return $invitation->refresh();
    }
}
