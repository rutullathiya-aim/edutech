<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithInvitationAuditAndMail;
use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Models\Invitation;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class ResendInvitation
{
    use InteractsWithInvitationAuditAndMail, InteractsWithStaffActions;

    /**
     * Rotate the invitation token, extend its expiry, and resend after commit within cooldown/send limits.
     *
     * @throws ModelNotFoundException<Invitation>
     * @throws ValidationException
     */
    public function handle(User $actor, Invitation $invitation): Invitation
    {
        $school = CurrentSchool::getOrFail();

        if ($invitation->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Invitation::class, [$invitation->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'resend', $invitation);

        return $this->transactionWithBackoff(function () use ($school, $actor, $invitation): Invitation {
            $lockedSchool = $this->lockSchool($school->id);

            $lockedInvitation = Invitation::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereKey($invitation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $lockedSchool->id, 'resend', $lockedInvitation);

            $maxSends = (int) config('invitations.max_sends', 5);

            if ($lockedInvitation->send_count >= $maxSends) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation has reached the maximum of :max sends.', ['max' => $maxSends]),
                ]);
            }

            $cooldownSeconds = (int) config('invitations.resend_cooldown_seconds', 60);
            $now = CarbonImmutable::now();

            if ($lockedInvitation->last_sent_at !== null
                && $lockedInvitation->last_sent_at->gt($now->subSeconds($cooldownSeconds))) {
                throw ValidationException::withMessages([
                    'invitation' => __('Please wait a minute before resending this invitation.'),
                ]);
            }

            $rawToken = Invitation::generateToken();
            $lockedInvitation->token_hash = Invitation::hashToken($rawToken);
            $lockedInvitation->expires_at = $now->addDays((int) config('invitations.expiry_days', 7));
            $lockedInvitation->last_sent_at = $now;
            $lockedInvitation->send_count++;
            $lockedInvitation->save();

            $this->logInvitationActivity(
                invitation: $lockedInvitation,
                actor: $actor,
                event: 'invitation_resent',
                description: 'Staff invitation resent',
                extraProperties: ['send_count' => $lockedInvitation->send_count],
            );

            $this->dispatchInvitationMailAfterCommit($lockedSchool, $actor, $lockedInvitation, $rawToken);

            return $lockedInvitation;
        });
    }
}
