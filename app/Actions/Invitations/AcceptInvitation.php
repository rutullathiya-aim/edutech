<?php

namespace App\Actions\Invitations;

use App\Actions\Invitations\Concerns\InteractsWithInvitationAcceptance;
use App\Concerns\InteractsWithTenantActions;
use App\Enums\SchoolRole;
use App\Exceptions\InvalidInvitationException;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Support\MobileNumber;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Lock an invitation's school and row with deadlock backoff and dispatch to the domain acceptance action.
 *
 * Password validation (including external HIBP `uncompromised()` checks in production) runs strictly
 * before entering `transactionWithBackoff()` so row locks on `schools`, `invitations`, `guardians`,
 * and `users` are never held across network I/O.
 *
 * @phpstan-import-type AcceptedInvitationResult from InteractsWithInvitationAcceptance
 * @phpstan-import-type ValidatedNewAccount from InteractsWithInvitationAcceptance
 * @phpstan-import-type ValidatedRecovery from InteractsWithInvitationAcceptance
 */
class AcceptInvitation
{
    use InteractsWithInvitationAcceptance, InteractsWithTenantActions;

    public function __construct(
        private readonly AcceptStaffInvitation $acceptStaffInvitation,
        private readonly AcceptParentInvitation $acceptParentInvitation,
    ) {}

    /**
     * Accept a pending staff or parent invitation atomically, or complete mobile-only parent password recovery.
     *
     * @param  array{name: string, password: string, terms?: bool}|null  $newAccountInput
     * @param  array{mobile?: string, confirm_mobile?: string, password: string}|null  $recoveryInput
     * @return AcceptedInvitationResult
     */
    public function handle(
        #[SensitiveParameter] string $rawToken,
        ?User $actingUser = null,
        #[SensitiveParameter] ?array $newAccountInput = null,
        #[SensitiveParameter] ?array $recoveryInput = null,
        ?string $exceptSessionId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        if (trim($rawToken) === '') {
            throw new InvalidInvitationException;
        }

        return $this->handleByTokenHash(
            tokenHash: Invitation::hashToken($rawToken),
            actingUser: $actingUser,
            newAccountInput: $newAccountInput,
            recoveryInput: $recoveryInput,
            exceptSessionId: $exceptSessionId,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }

    /**
     * Accept a pending invitation looked up directly by its SHA-256 token hash.
     *
     * New-account passwords are validated (Password::defaults() calls HIBP outside local and testing)
     * before any row lock is taken. The IP address and browser are kept as proof that a new account
     * accepted the terms.
     *
     * @param  array{name: string, password: string, terms?: bool}|null  $newAccountInput
     * @param  array{mobile?: string, confirm_mobile?: string, password: string}|null  $recoveryInput
     * @return AcceptedInvitationResult
     */
    public function handleByTokenHash(
        #[SensitiveParameter] string $tokenHash,
        ?User $actingUser = null,
        #[SensitiveParameter] ?array $newAccountInput = null,
        #[SensitiveParameter] ?array $recoveryInput = null,
        ?string $exceptSessionId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        if (preg_match('/^[a-f0-9]{64}\z/', $tokenHash) !== 1) {
            throw new InvalidInvitationException;
        }

        $invitationLookup = Invitation::withoutGlobalScope(SchoolScope::class)
            ->where('token_hash', $tokenHash)
            ->first(['id', 'school_id', 'role', 'guardian_id', 'email', 'mobile', 'expires_at', 'accepted_at', 'revoked_at']);

        if (! $invitationLookup instanceof Invitation || ! $invitationLookup->isPending()) {
            throw new InvalidInvitationException;
        }

        $schoolLookup = School::query()
            ->whereKey($invitationLookup->school_id)
            ->first(['id', 'status', 'deleted_at']);

        if (! $schoolLookup instanceof School || ! $schoolLookup->isActive()) {
            throw new InvalidInvitationException;
        }

        $validatedNewAccount = null;
        $validatedRecovery = null;

        if ($invitationLookup->role === SchoolRole::Parent && $invitationLookup->guardian_id !== null) {
            $hasLinkedStudent = StudentGuardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $invitationLookup->school_id)
                ->where('guardian_id', $invitationLookup->guardian_id)
                ->exists();

            if (! $hasLinkedStudent) {
                throw new InvalidInvitationException;
            }

            $guardianUserId = Guardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $invitationLookup->school_id)
                ->whereKey($invitationLookup->guardian_id)
                ->value('user_id');

            if (is_string($guardianUserId) && $guardianUserId !== '') {
                if ($this->shouldPrevalidateRecovery($invitationLookup, $guardianUserId)) {
                    $validatedRecovery = $this->validateRecoveryInput($recoveryInput);
                }
            } elseif (! $actingUser instanceof User && ! $this->existingParentUserMatches($invitationLookup)) {
                $validatedNewAccount = $this->validateNewAccountInput($newAccountInput);
            }
        } elseif (! $actingUser instanceof User && $invitationLookup->role->isStaff() && $invitationLookup->guardian_id === null) {
            if (is_string($invitationLookup->email)
                && trim($invitationLookup->email) !== ''
                && ! User::query()->where('email', Str::lower(trim($invitationLookup->email)))->exists()) {
                $validatedNewAccount = $this->validateNewAccountInput($newAccountInput);
            }
        }

        return $this->transactionWithBackoff(function () use (
            $invitationLookup,
            $actingUser,
            $newAccountInput,
            $recoveryInput,
            $validatedNewAccount,
            $validatedRecovery,
            $exceptSessionId,
            $ipAddress,
            $userAgent,
        ): array {
            $school = School::query()
                ->whereKey($invitationLookup->school_id)
                ->lockForUpdate()
                ->first();

            if (! $school instanceof School || ! $school->isActive()) {
                throw new InvalidInvitationException;
            }

            $lockedInvitation = Invitation::withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($invitationLookup->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedInvitation instanceof Invitation || ! $lockedInvitation->isPending()) {
                throw new InvalidInvitationException;
            }

            if ($lockedInvitation->role === SchoolRole::Parent) {
                return $this->acceptParentInvitation->handle(
                    school: $school,
                    lockedInvitation: $lockedInvitation,
                    actingUser: $actingUser,
                    newAccountInput: $newAccountInput,
                    recoveryInput: $recoveryInput,
                    validatedNewAccount: $validatedNewAccount,
                    validatedRecovery: $validatedRecovery,
                    disallowNetworkValidation: true,
                    exceptSessionId: $exceptSessionId,
                    ipAddress: $ipAddress,
                    userAgent: $userAgent,
                );
            }

            if ($lockedInvitation->role->isStaff() && $lockedInvitation->guardian_id === null) {
                return $this->acceptStaffInvitation->handle(
                    school: $school,
                    lockedInvitation: $lockedInvitation,
                    actingUser: $actingUser,
                    newAccountInput: $newAccountInput,
                    validatedNewAccount: $validatedNewAccount,
                    disallowNetworkValidation: true,
                    exceptSessionId: $exceptSessionId,
                    ipAddress: $ipAddress,
                    userAgent: $userAgent,
                );
            }

            throw new InvalidInvitationException;
        });
    }

    /**
     * Check whether a linked guardian mobile-only recovery invite will proceed to password validation.
     */
    private function shouldPrevalidateRecovery(Invitation $invitation, string $guardianUserId): bool
    {
        if ($invitation->email !== null) {
            return false;
        }

        $linkedUser = User::query()
            ->whereKey($guardianUserId)
            ->first(['id', 'email', 'mobile']);

        if (! $linkedUser instanceof User
            || $linkedUser->email !== null
            || $linkedUser->mobile === null
            || ! MobileNumber::isValid($linkedUser->mobile)) {
            return false;
        }

        return ! $linkedUser->activeSchools()->where('schools.id', '!=', $invitation->school_id)->exists();
    }

    /**
     * Determine whether an unauthenticated parent invite's channel already belongs to an existing user.
     */
    private function existingParentUserMatches(Invitation $invitation): bool
    {
        if (is_string($invitation->email) && trim($invitation->email) !== '') {
            return User::query()->where('email', Str::lower(trim($invitation->email)))->exists();
        }

        $normalizedMobile = is_string($invitation->mobile) ? MobileNumber::normalize($invitation->mobile) : null;

        if ($normalizedMobile !== null && MobileNumber::isValid($normalizedMobile)) {
            return User::query()->where('mobile', $normalizedMobile)->exists();
        }

        return false;
    }
}
