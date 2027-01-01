<?php

namespace App\Actions\Staff\Steps;

use App\Actions\Invitations\Concerns\LogsInvitationActivity;
use App\Enums\SchoolRole;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Revoke open staff invitations that a staff member sent but can no longer send, inside an active locked transaction.
 *
 * Stops a disabled or demoted staff member's pending invitations from granting access after their own access is reduced.
 */
final readonly class RevokeOutgoingInvitations
{
    use LogsInvitationActivity;

    /**
     * Revoke each locked invitation whose role the sender's remaining staff role cannot assign, or every one when the sender is disabled.
     *
     * @param  Collection<int, Invitation>  $lockedInvitations  Open staff invitations sent by the staff member, locked by the caller.
     */
    public function handle(User $actor, Collection $lockedInvitations, ?SchoolRole $remainingRole): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('RevokeOutgoingInvitations must run inside an active database transaction.');
        }

        $sendableRoles = $remainingRole !== null ? SchoolRole::assignableBy($remainingRole) : [];

        foreach ($lockedInvitations as $invitation) {
            if (in_array($invitation->role, $sendableRoles, true)) {
                continue;
            }

            $invitation->revoke();

            $this->logInvitationActivity(
                invitation: $invitation,
                actor: $actor,
                event: 'invitation_revoked',
                description: 'Staff invitation revoked because its sender can no longer send it',
                extraProperties: ['reason' => $remainingRole === null ? 'inviter_disabled' : 'inviter_role_changed'],
            );
        }
    }
}
