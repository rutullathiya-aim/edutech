<?php

namespace App\Actions\Guardians\Concerns;

use App\Actions\Invitations\Concerns\LogsInvitationActivity;
use App\Concerns\InteractsWithTenantActions;
use App\Enums\SchoolRole;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Notifications\ParentInvitationNotification;
use App\Support\EmailMasker;
use App\Support\MobileMasker;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Shared locking, authorization, validation, revocation, and audit helpers for guardian portal invitations.
 *
 * Canonical lock order: School -> Guardian -> open Invitation(s) -> User -> Membership.
 */
trait InteractsWithGuardianInvitations
{
    use InteractsWithTenantActions, LogsInvitationActivity;

    /**
     * Lock a guardian belonging to the specified school for update.
     *
     * @throws ModelNotFoundException<Guardian>
     */
    protected function lockGuardian(string $schoolId, string $guardianId): Guardian
    {
        return Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($guardianId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock the school and guardian in canonical order and authorize the actor for guardian management.
     *
     * @return array{school: School, guardian: Guardian}
     */
    protected function lockAndAuthorizeGuardian(User $actor, string $schoolId, string $guardianId): array
    {
        $lockedSchool = $this->lockSchool($schoolId);
        $lockedGuardian = $this->lockGuardian($lockedSchool->id, $guardianId);

        $this->authorizeLockedActor($actor, $lockedSchool->id, 'update', $lockedGuardian);

        return [
            'school' => $lockedSchool,
            'guardian' => $lockedGuardian,
        ];
    }

    /**
     * Lock a guardian-bound Parent invitation scoped to the given school and guardian.
     *
     * @throws ModelNotFoundException<Invitation>
     */
    protected function lockGuardianInvitation(string $schoolId, string $guardianId, string $invitationId): Invitation
    {
        return Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('guardian_id', $guardianId)
            ->where('role', SchoolRole::Parent)
            ->whereKey($invitationId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock all open invitations for a guardian inside the given school in deterministic order.
     *
     * @return Collection<int, Invitation>
     */
    protected function lockOpenGuardianInvitations(string $schoolId, string $guardianId): Collection
    {
        return Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('guardian_id', $guardianId)
            ->open()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Ensure the guardian is linked to at least one student (any status) in the school.
     *
     * @throws ValidationException
     */
    protected function ensureGuardianHasLinkedStudent(string $schoolId, string $guardianId): void
    {
        $hasLinkedStudent = StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('guardian_id', $guardianId)
            ->exists();

        if (! $hasLinkedStudent) {
            throw ValidationException::withMessages([
                'guardian' => __('Link this guardian to at least one student before inviting them to the parent portal.'),
            ]);
        }
    }

    /**
     * Lock the guardian's linked user and school membership and verify mobile-only recovery eligibility.
     *
     * @throws ValidationException
     */
    protected function lockAndValidateLinkedUserForRecovery(string $schoolId, Guardian $lockedGuardian): User
    {
        $linkedUser = User::query()
            ->whereKey($lockedGuardian->user_id)
            ->lockForUpdate()
            ->first();

        if (! $linkedUser instanceof User) {
            throw ValidationException::withMessages([
                'guardian' => __('The linked user account could not be found.'),
            ]);
        }

        Membership::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('user_id', $linkedUser->id)
            ->lockForUpdate()
            ->first();

        if ($linkedUser->email !== null) {
            throw ValidationException::withMessages([
                'guardian' => __('This guardian already has a portal account with an email address. Ask them to use Forgot Password.'),
            ]);
        }

        if ($linkedUser->activeSchools()->where('schools.id', '!=', $schoolId)->exists()) {
            throw ValidationException::withMessages([
                'guardian' => __('Recovery links cannot be issued for accounts active in multiple schools.'),
            ]);
        }

        if ($linkedUser->mobile === null) {
            throw ValidationException::withMessages([
                'guardian' => __('This linked account does not have a mobile number for recovery.'),
            ]);
        }

        return $linkedUser;
    }

    /**
     * Enforce the per-school daily guardian invitation limit using the IST calendar day.
     *
     * Scoped to guardian Parent invitations so staff invitations never consume the parent quota.
     *
     * @throws ValidationException
     */
    protected function ensureWithinDailyInvitationLimit(string $schoolId, string $errorKey = 'guardian'): void
    {
        $dailyLimit = (int) config('invitations.daily_limit', 50);
        $sentTodayCount = Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereNotNull('guardian_id')
            ->where('role', SchoolRole::Parent)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($sentTodayCount >= $dailyLimit) {
            throw ValidationException::withMessages([
                $errorKey => __('Daily invitation limit of :limit reached for this school.', ['limit' => $dailyLimit]),
            ]);
        }
    }

    /**
     * Lock and revoke all open invitations for a locked guardian in the given school.
     */
    protected function revokeOpenGuardianInvitations(
        User $actor,
        string $schoolId,
        Guardian $lockedGuardian,
        string $reason = 'guardian_unlinked',
    ): int {
        $openInvitations = $this->lockOpenGuardianInvitations($schoolId, $lockedGuardian->id);

        return $this->revokeLockedGuardianInvitations($actor, $openInvitations, $reason);
    }

    /**
     * Revoke an already-locked collection of open guardian invitations with audit entries.
     *
     * @param  Collection<int, Invitation>  $openInvitations
     */
    protected function revokeLockedGuardianInvitations(
        User $actor,
        Collection $openInvitations,
        string $reason,
    ): int {
        $revokedCount = 0;

        foreach ($openInvitations as $openInvitation) {
            if ($openInvitation->isRevoked()) {
                continue;
            }

            $this->revokeGuardianInvitationWithAudit($actor, $openInvitation, $reason);
            $revokedCount++;
        }

        return $revokedCount;
    }

    /**
     * Revoke a single locked guardian invitation and record an audit entry with masked contact details.
     */
    protected function revokeGuardianInvitationWithAudit(
        User $actor,
        Invitation $lockedInvitation,
        string $reason,
    ): void {
        $lockedInvitation->revoke();

        activity('guardian')
            ->causedBy($actor)
            ->performedOn($lockedInvitation)
            ->event('guardian_invitation_revoked')
            ->withProperties([
                'guardian_id' => $lockedInvitation->guardian_id,
                'invitation_id' => $lockedInvitation->id,
                'contact' => $lockedInvitation->maskedContact(),
                'reason' => $reason,
                'actor_id' => $actor->id,
            ])
            ->log('Guardian invitation revoked');
    }

    /**
     * Issue a new guardian invitation record with a freshly generated token and masked audit entry.
     *
     * @param  array<string, mixed>  $extraAuditProperties
     * @return array{0: Invitation, 1: string}
     */
    protected function createGuardianInvitationWithAudit(
        School $school,
        User $actor,
        Guardian $guardian,
        ?string $email,
        ?string $mobile,
        string $event,
        string $description,
        string $channel,
        bool $isRecovery,
        array $extraAuditProperties = [],
    ): array {
        [$invitation, $rawToken] = Invitation::createWithToken([
            'school_id' => $school->id,
            'guardian_id' => $guardian->id,
            'name' => $guardian->name,
            'email' => $email,
            'mobile' => $mobile,
            'role' => SchoolRole::Parent,
            'invited_by' => $actor->id,
            'last_sent_at' => now(),
        ]);

        $this->logGuardianInvitationActivity(
            invitation: $invitation,
            actor: $actor,
            event: $event,
            description: $description,
            extraProperties: [
                'channel' => $channel,
                'is_recovery' => $isRecovery,
                ...$extraAuditProperties,
            ],
        );

        return [$invitation, $rawToken];
    }

    /**
     * Record a token-free guardian invitation lifecycle audit entry using masked contacts only.
     *
     * @param  array<string, mixed>  $extraProperties
     */
    protected function logGuardianInvitationActivity(
        Invitation $invitation,
        User $actor,
        string $event,
        string $description,
        array $extraProperties = [],
    ): void {
        activity('guardian')
            ->causedBy($actor)
            ->performedOn($invitation)
            ->event($event)
            ->withProperties([
                'guardian_id' => $invitation->guardian_id,
                'invitation_id' => $invitation->id,
                'role' => $invitation->role->value,
                'contact' => $invitation->maskedContact(),
                'email' => $invitation->email !== null ? EmailMasker::mask($invitation->email) : null,
                'mobile' => $invitation->mobile !== null ? MobileMasker::mask($invitation->mobile) : null,
                'actor_id' => $actor->id,
                ...$extraProperties,
            ])
            ->log($description);
    }

    /**
     * Queue the encrypted parent portal invitation email after the database transaction commits.
     */
    protected function dispatchGuardianInvitationMailAfterCommit(
        School $school,
        Invitation $invitation,
        #[SensitiveParameter] string $rawToken,
    ): void {
        $recipientEmail = (string) $invitation->email;
        $notification = new ParentInvitationNotification(
            $school,
            $invitation,
            $rawToken,
            $invitation->id,
            $invitation->token_hash,
        );

        // ParentInvitationNotification implements ShouldQueueAfterCommit, so dispatching directly
        // waits for the enclosing DB transaction to commit without an extra DB::afterCommit wrapper.
        Notification::route('mail', $recipientEmail)->notify($notification);
    }

    /**
     * Build the single-use activation URL for a guardian invitation raw token.
     */
    protected function activationUrlForToken(#[SensitiveParameter] string $rawToken): string
    {
        return Route::has('invitations.show')
            ? route('invitations.show', ['token' => $rawToken])
            : url('/invitations/'.$rawToken);
    }
}
