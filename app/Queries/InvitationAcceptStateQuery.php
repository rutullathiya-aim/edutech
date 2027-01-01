<?php

namespace App\Queries;

use App\Enums\InvitationAcceptState;
use App\Enums\SchoolRole;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Scopes\SchoolScope;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Support\MobileNumber;
use Illuminate\Support\Str;

/**
 * Decides which acceptance flow a pending invitation leads to, from unlocked reads.
 *
 * The single source of truth for the accept screen, which shows the matching form, and for AcceptInvitation,
 * which validates a new-account or recovery password before taking row locks. AcceptStaffInvitation and
 * AcceptParentInvitation still re-check every rule on the locked rows.
 */
class InvitationAcceptStateQuery
{
    /**
     * Resolve the acceptance flow for a pending invitation and the signed-in user, if any.
     */
    public function resolve(Invitation $invitation, ?User $actingUser): InvitationAcceptState
    {
        if ($invitation->role === SchoolRole::Parent) {
            return $this->resolveParentState($invitation, $actingUser);
        }

        if ($invitation->role->isStaff() && $invitation->guardian_id === null) {
            return $this->resolveEmailState($invitation->email, $actingUser);
        }

        return InvitationAcceptState::Invalid;
    }

    /**
     * Resolve the state for a guardian-bound parent invitation, or its mobile-only password recovery link.
     */
    private function resolveParentState(Invitation $invitation, ?User $actingUser): InvitationAcceptState
    {
        if ($invitation->guardian_id === null) {
            return InvitationAcceptState::Invalid;
        }

        $guardian = Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $invitation->school_id)
            ->whereKey($invitation->guardian_id)
            ->first(['id', 'user_id']);

        if (! $guardian instanceof Guardian) {
            return InvitationAcceptState::Invalid;
        }

        $hasLinkedStudent = StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $invitation->school_id)
            ->where('guardian_id', $guardian->id)
            ->exists();

        if (! $hasLinkedStudent) {
            return InvitationAcceptState::Invalid;
        }

        if ($guardian->user_id !== null) {
            return $this->isEligibleForMobileRecovery($invitation, $guardian->user_id)
                ? InvitationAcceptState::MobileRecovery
                : InvitationAcceptState::Invalid;
        }

        if (is_string($invitation->email) && trim($invitation->email) !== '') {
            return $this->resolveEmailState($invitation->email, $actingUser);
        }

        return $this->resolveMobileState($invitation->mobile, $actingUser);
    }

    /**
     * Allow recovery only for a mobile-only invitation whose linked account has no email, a valid mobile, and no other school.
     */
    private function isEligibleForMobileRecovery(Invitation $invitation, string $linkedUserId): bool
    {
        if ($invitation->email !== null) {
            return false;
        }

        $linkedUser = User::query()
            ->whereKey($linkedUserId)
            ->first(['id', 'email', 'mobile']);

        if (! $linkedUser instanceof User
            || $linkedUser->email !== null
            || ! MobileNumber::isValid($linkedUser->mobile)) {
            return false;
        }

        return ! $linkedUser->activeSchools()->where('schools.id', '!=', $invitation->school_id)->exists();
    }

    /**
     * Resolve the account state for an email-verified invitation.
     */
    private function resolveEmailState(?string $rawEmail, ?User $actingUser): InvitationAcceptState
    {
        if (! is_string($rawEmail) || trim($rawEmail) === '') {
            return InvitationAcceptState::Invalid;
        }

        $invitedEmail = Str::lower(trim($rawEmail));

        if ($actingUser instanceof User) {
            return Str::lower(trim((string) $actingUser->email)) === $invitedEmail
                ? InvitationAcceptState::ExistingLoggedIn
                : InvitationAcceptState::WrongUser;
        }

        return User::query()->where('email', $invitedEmail)->exists()
            ? InvitationAcceptState::MustLogin
            : InvitationAcceptState::CreateAccount;
    }

    /**
     * Resolve the account state for a mobile-only parent invitation.
     */
    private function resolveMobileState(?string $rawMobile, ?User $actingUser): InvitationAcceptState
    {
        $invitedMobile = MobileNumber::normalize($rawMobile);

        if ($invitedMobile === null || ! MobileNumber::isValid($invitedMobile)) {
            return InvitationAcceptState::Invalid;
        }

        if ($actingUser instanceof User) {
            return MobileNumber::normalize($actingUser->mobile) === $invitedMobile
                ? InvitationAcceptState::ExistingLoggedIn
                : InvitationAcceptState::WrongUser;
        }

        return User::query()->where('mobile', $invitedMobile)->exists()
            ? InvitationAcceptState::MustLogin
            : InvitationAcceptState::CreateAccount;
    }
}
