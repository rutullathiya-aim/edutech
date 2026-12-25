<?php

namespace App\Actions\Invitations;

use App\Actions\Invitations\Concerns\InteractsWithInvitationAcceptance;
use App\Enums\SchoolRole;
use App\Exceptions\InvalidInvitationException;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Support\MobileMasker;
use App\Support\MobileNumber;
use App\Support\TermsConsent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/**
 * Accept a guardian-bound parent portal invitation or complete single-school mobile-only password recovery.
 *
 * @phpstan-import-type AcceptedInvitationResult from InteractsWithInvitationAcceptance
 * @phpstan-import-type ValidatedNewAccount from InteractsWithInvitationAcceptance
 * @phpstan-import-type ValidatedRecovery from InteractsWithInvitationAcceptance
 */
class AcceptParentInvitation
{
    use InteractsWithInvitationAcceptance;

    /**
     * Accept a guardian-bound parent portal invitation or complete mobile-only password recovery.
     *
     * @param  array{name: string, password: string, terms?: bool}|null  $newAccountInput
     * @param  array{mobile?: string, confirm_mobile?: string, password: string}|null  $recoveryInput
     * @param  ValidatedNewAccount|null  $validatedNewAccount
     * @param  ValidatedRecovery|null  $validatedRecovery
     * @return AcceptedInvitationResult
     */
    public function handle(
        School $school,
        Invitation $lockedInvitation,
        ?User $actingUser = null,
        #[SensitiveParameter] ?array $newAccountInput = null,
        #[SensitiveParameter] ?array $recoveryInput = null,
        #[SensitiveParameter] ?array $validatedNewAccount = null,
        #[SensitiveParameter] ?array $validatedRecovery = null,
        bool $disallowNetworkValidation = false,
        ?string $exceptSessionId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('AcceptParentInvitation must run inside an active database transaction.');
        }

        if ($lockedInvitation->guardian_id === null) {
            throw new InvalidInvitationException;
        }

        $lockedGuardian = Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->whereKey($lockedInvitation->guardian_id)
            ->lockForUpdate()
            ->first();

        if (! $lockedGuardian instanceof Guardian) {
            throw new InvalidInvitationException;
        }

        $hasLinkedStudent = StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->where('guardian_id', $lockedGuardian->id)
            ->exists();

        if (! $hasLinkedStudent) {
            throw new InvalidInvitationException;
        }

        if ($lockedGuardian->user_id !== null) {
            return $this->completeParentMobileRecovery(
                $school,
                $lockedInvitation,
                $lockedGuardian,
                $recoveryInput,
                $validatedRecovery,
                $disallowNetworkValidation,
            );
        }

        [$channel, $normalizedInvitedEmail, $normalizedInvitedMobile] = $this->resolveParentVerifiedChannel($lockedInvitation);
        $now = CarbonImmutable::now();

        if ($actingUser instanceof User) {
            $user = User::query()
                ->whereKey($actingUser->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertActingUserMatchesChannel($user, $lockedInvitation, $channel, $normalizedInvitedEmail, $normalizedInvitedMobile, $now, $exceptSessionId);
            $isNewAccount = false;
        } else {
            $user = $this->createParentUserFromChannel(
                $channel,
                $normalizedInvitedEmail,
                $normalizedInvitedMobile,
                $newAccountInput,
                $now,
                $validatedNewAccount,
                $disallowNetworkValidation,
            );
            $isNewAccount = true;
        }

        $conflictingGuardian = Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->where('user_id', $user->id)
            ->whereKeyNot($lockedGuardian->id)
            ->exists();

        if ($conflictingGuardian) {
            throw ValidationException::withMessages([
                'invitation' => __('This account is already linked to another guardian profile in this school.'),
            ]);
        }

        return $this->runWithSchoolPermissions($school, $user, function () use (
            $school,
            $user,
            $lockedInvitation,
            $lockedGuardian,
            $channel,
            $isNewAccount,
            $now,
            $ipAddress,
            $userAgent,
        ): array {
            $membership = $this->ensureActiveParentMembershipAndRole($school, $user, $now);

            $lockedGuardian->user_id = $user->id;
            $lockedGuardian->save();

            $lockedInvitation->accept($user, $now);

            $properties = [
                'guardian_id' => $lockedGuardian->id,
                'invitation_id' => $lockedInvitation->id,
                'role' => $lockedInvitation->role->value,
                'channel' => $channel,
                'contact' => $lockedInvitation->maskedContact(),
                'email' => $lockedInvitation->email !== null ? $lockedInvitation->maskedEmail() : null,
                'mobile' => $lockedInvitation->mobile !== null ? $lockedInvitation->maskedMobile() : null,
                'actor_id' => $user->id,
                'created_account' => $isNewAccount,
            ];

            if ($isNewAccount) {
                $properties = [...$properties, ...TermsConsent::properties($now, $ipAddress, $userAgent)];
            }

            activity('guardian')
                ->causedBy($user)
                ->performedOn($lockedInvitation)
                ->event('parent_invitation_accepted')
                ->withProperties($properties)
                ->log('Parent portal invitation accepted');

            return [
                'user' => $user,
                'school' => $school,
                'membership' => $membership,
                'invitation' => $lockedInvitation,
            ];
        });
    }

    /**
     * Complete single-school mobile-only parent password recovery after verifying the full mobile number.
     *
     * @param  array{mobile?: string, confirm_mobile?: string, password: string}|null  $recoveryInput
     * @param  ValidatedRecovery|null  $validatedRecovery
     * @return AcceptedInvitationResult
     */
    private function completeParentMobileRecovery(
        School $school,
        Invitation $lockedInvitation,
        Guardian $lockedGuardian,
        #[SensitiveParameter] ?array $recoveryInput,
        #[SensitiveParameter] ?array $validatedRecovery = null,
        bool $disallowNetworkValidation = false,
    ): array {
        if ($lockedInvitation->email !== null) {
            throw new InvalidInvitationException;
        }

        $user = User::query()
            ->whereKey($lockedGuardian->user_id)
            ->lockForUpdate()
            ->first();

        if (! $user instanceof User) {
            throw new InvalidInvitationException;
        }

        if ($user->email !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('This account has an email address. Use Forgot Password on the login page instead.'),
            ]);
        }

        if ($user->mobile === null || ! MobileNumber::isValid($user->mobile)) {
            throw ValidationException::withMessages([
                'invitation' => __('This account does not have a valid mobile number for recovery.'),
            ]);
        }

        if ($user->activeSchools()->where('schools.id', '!=', $school->id)->exists()) {
            throw ValidationException::withMessages([
                'invitation' => __('Recovery links cannot be used for accounts active in multiple schools.'),
            ]);
        }

        if ($validatedRecovery !== null) {
            $recovery = $validatedRecovery;
        } elseif ($disallowNetworkValidation) {
            $this->throwRetryableAcceptanceConflict();
        } else {
            $recovery = $this->validateRecoveryInput($recoveryInput);
        }

        $mobileField = $recovery['mobile_field'];
        $normalizedConfirmMobile = $recovery['normalized_mobile'];

        if ($normalizedConfirmMobile === null
            || ! MobileNumber::isValid($normalizedConfirmMobile)
            || ! hash_equals($user->mobile, $normalizedConfirmMobile)) {
            throw ValidationException::withMessages([
                $mobileField => __('The mobile number does not match the account on this invitation.'),
            ]);
        }

        $now = CarbonImmutable::now();
        $user->password = $recovery['password'];
        $user->mobile_verified_at ??= $now;
        $user->setRememberToken(Str::random(60));
        $user->save();

        return $this->runWithSchoolPermissions($school, $user, function () use ($school, $user, $lockedInvitation, $lockedGuardian, $now): array {
            $membership = $this->ensureActiveParentMembershipAndRole($school, $user, $now);

            $lockedInvitation->accept($user, $now);

            if (config('session.driver') === 'database') {
                /** @var string|null $connection */
                $connection = config('session.connection');
                /** @var string $table */
                $table = config('session.table', 'sessions');

                DB::connection($connection)
                    ->table($table)
                    ->where('user_id', $user->id)
                    ->delete();
            }

            activity('guardian')
                ->causedBy($user)
                ->performedOn($lockedInvitation)
                ->event('parent_password_reset_via_link')
                ->withProperties([
                    'guardian_id' => $lockedGuardian->id,
                    'invitation_id' => $lockedInvitation->id,
                    'user_id' => $user->id,
                    'contact' => $lockedInvitation->maskedContact(),
                    'mobile' => MobileMasker::mask($user->mobile),
                ])
                ->log('Parent password reset via recovery link');

            return [
                'user' => $user,
                'school' => $school,
                'membership' => $membership,
                'invitation' => $lockedInvitation,
            ];
        });
    }

    /**
     * Resolve the verified contact channel ('email' or 'mobile') and normalized contact values for a parent invitation.
     *
     * @return array{0: 'email'|'mobile', 1: string|null, 2: string|null}
     */
    private function resolveParentVerifiedChannel(Invitation $lockedInvitation): array
    {
        $rawEmail = $lockedInvitation->email;
        $rawMobile = $lockedInvitation->mobile;
        $normalizedMobile = is_string($rawMobile) && MobileNumber::isValid($rawMobile)
            ? MobileNumber::normalize($rawMobile)
            : null;

        if (is_string($rawEmail) && trim($rawEmail) !== '') {
            return ['email', Str::lower(trim($rawEmail)), $normalizedMobile];
        }

        if ($normalizedMobile !== null) {
            return ['mobile', null, $normalizedMobile];
        }

        throw new InvalidInvitationException;
    }

    /**
     * Verify an already-signed-in user matches the invitation's verified channel and stamp verification if unset.
     *
     * @param  'email'|'mobile'  $channel
     */
    private function assertActingUserMatchesChannel(
        User $user,
        Invitation $lockedInvitation,
        string $channel,
        ?string $normalizedInvitedEmail,
        ?string $normalizedInvitedMobile,
        CarbonImmutable $now,
        ?string $exceptSessionId = null,
    ): void {
        if ($channel === 'email') {
            if (Str::lower(trim((string) $user->email)) !== $normalizedInvitedEmail) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation was sent to :email. Log out, sign in with that account, then open the invitation link again.', [
                        'email' => $lockedInvitation->maskedEmail(),
                    ]),
                ]);
            }

            $this->verifyContactAndRevokeOtherSessions($user, 'email', $now, $exceptSessionId);

            return;
        }

        if (MobileNumber::normalize($user->mobile) !== $normalizedInvitedMobile) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation was sent to :contact. Log out, sign in with that account, then open the invitation link again.', [
                    'contact' => $lockedInvitation->maskedContact(),
                ]),
            ]);
        }

        $this->verifyContactAndRevokeOtherSessions($user, 'mobile', $now, $exceptSessionId);
    }

    /**
     * Ensure no existing account already owns the verified channel and create a new parent user account.
     *
     * @param  'email'|'mobile'  $channel
     * @param  array{name: string, password: string, terms?: bool}|null  $newAccountInput
     * @param  ValidatedNewAccount|null  $validatedNewAccount
     */
    private function createParentUserFromChannel(
        string $channel,
        ?string $normalizedInvitedEmail,
        ?string $normalizedInvitedMobile,
        #[SensitiveParameter] ?array $newAccountInput,
        CarbonImmutable $now,
        #[SensitiveParameter] ?array $validatedNewAccount = null,
        bool $disallowNetworkValidation = false,
    ): User {
        if ($channel === 'email' && $normalizedInvitedEmail !== null) {
            $existingUser = User::query()
                ->where('email', $normalizedInvitedEmail)
                ->lockForUpdate()
                ->first();

            if ($existingUser instanceof User) {
                throw ValidationException::withMessages([
                    'invitation' => __('You already have an account. Log in to accept.'),
                ]);
            }

            if ($validatedNewAccount !== null) {
                $validatedAccount = $validatedNewAccount;
            } elseif ($disallowNetworkValidation) {
                $this->throwRetryableAcceptanceConflict();
            } else {
                $validatedAccount = $this->validateNewAccountInput($newAccountInput);
            }

            $newUserMobile = null;
            if ($normalizedInvitedMobile !== null) {
                $mobileAvailable = User::query()
                    ->where('mobile', $normalizedInvitedMobile)
                    ->lockForUpdate()
                    ->doesntExist();

                if ($mobileAvailable) {
                    $newUserMobile = $normalizedInvitedMobile;
                }
            }

            $user = new User([
                'name' => $validatedAccount['name'],
                'email' => $normalizedInvitedEmail,
                'mobile' => $newUserMobile,
                'password' => $validatedAccount['password'],
            ]);
            $user->email_verified_at = $now;
            $user->mobile_verified_at = null;
            $user->save();

            return $user;
        }

        $existingUser = User::query()
            ->where('mobile', $normalizedInvitedMobile)
            ->lockForUpdate()
            ->first();

        if ($existingUser instanceof User) {
            throw ValidationException::withMessages([
                'invitation' => __('You already have an account. Log in to accept.'),
            ]);
        }

        if ($validatedNewAccount !== null) {
            $validatedAccount = $validatedNewAccount;
        } elseif ($disallowNetworkValidation) {
            $this->throwRetryableAcceptanceConflict();
        } else {
            $validatedAccount = $this->validateNewAccountInput($newAccountInput);
        }

        $user = new User([
            'name' => $validatedAccount['name'],
            'email' => null,
            'mobile' => $normalizedInvitedMobile,
            'password' => $validatedAccount['password'],
        ]);
        $user->mobile_verified_at = $now;
        $user->save();

        return $user;
    }

    /**
     * Lock or create the parent's school membership (reactivating disabled memberships while leaving any disabled staff profile untouched) and assign Parent role.
     */
    private function ensureActiveParentMembershipAndRole(School $school, User $user, CarbonImmutable $now): Membership
    {
        $existingMembership = Membership::query()
            ->where('school_id', $school->id)
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->first();

        if ($existingMembership instanceof Membership) {
            if (! $existingMembership->isActive()) {
                $existingMembership->activate();
            }

            $membership = $existingMembership;
        } else {
            $membership = new Membership([
                'joined_at' => $now,
            ]);
            $membership->school_id = $school->id;
            $membership->user_id = $user->id;
            $membership->save();
        }

        if (! $user->hasRole(SchoolRole::Parent->value)) {
            $user->assignRole(SchoolRole::Parent->value);
        }

        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');

        return $membership;
    }
}
