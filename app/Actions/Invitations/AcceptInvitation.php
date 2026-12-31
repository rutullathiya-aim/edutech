<?php

namespace App\Actions\Invitations;

use App\Actions\Invitations\Concerns\InteractsWithInvitationAcceptance;
use App\Concerns\InteractsWithTenantActions;
use App\Enums\InvitationAcceptState;
use App\Enums\SchoolRole;
use App\Exceptions\InvalidInvitationException;
use App\Models\Invitation;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Queries\InvitationAcceptStateQuery;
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
        private readonly InvitationAcceptStateQuery $acceptStateQuery,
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

        // The accept screen picks its form from the same state, so the password validated here is the one that form collected.
        // An invalid state still goes on to the locked domain action, which rejects it with its specific error.
        $acceptState = $this->acceptStateQuery->resolve($invitationLookup, $actingUser);

        $validatedNewAccount = $acceptState === InvitationAcceptState::CreateAccount
            ? $this->validateNewAccountInput($newAccountInput)
            : null;
        $validatedRecovery = $acceptState === InvitationAcceptState::MobileRecovery
            ? $this->validateRecoveryInput($recoveryInput)
            : null;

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
}
