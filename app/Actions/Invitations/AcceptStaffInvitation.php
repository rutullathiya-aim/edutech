<?php

namespace App\Actions\Invitations;

use App\Actions\Invitations\Concerns\InteractsWithInvitationAcceptance;
use App\Actions\Invitations\Concerns\LogsInvitationActivity;
use App\Enums\MembershipStatus;
use App\Exceptions\InvalidInvitationException;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\TermsConsent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/**
 * Accept a pending email-based staff invitation inside an active locked transaction.
 *
 * @phpstan-import-type AcceptedInvitationResult from InteractsWithInvitationAcceptance
 * @phpstan-import-type ValidatedNewAccount from InteractsWithInvitationAcceptance
 */
class AcceptStaffInvitation
{
    use InteractsWithInvitationAcceptance, LogsInvitationActivity;

    /**
     * Accept a pending staff invitation for an existing authenticated user or new guest account.
     *
     * @param  array{name: string, password: string, terms?: bool}|null  $newAccountInput
     * @param  ValidatedNewAccount|null  $validatedNewAccount
     * @return AcceptedInvitationResult
     */
    public function handle(
        School $school,
        Invitation $lockedInvitation,
        ?User $actingUser = null,
        #[SensitiveParameter] ?array $newAccountInput = null,
        #[SensitiveParameter] ?array $validatedNewAccount = null,
        bool $disallowNetworkValidation = false,
        ?string $exceptSessionId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('AcceptStaffInvitation must run inside an active database transaction.');
        }

        if (
            ! $school->isActive()
            || $lockedInvitation->school_id !== $school->id
            || ! $lockedInvitation->isPending()
            || $lockedInvitation->guardian_id !== null
            || ! $lockedInvitation->role->isStaff()
        ) {
            throw new InvalidInvitationException;
        }

        $invitedEmail = $lockedInvitation->email;

        if (! is_string($invitedEmail) || trim($invitedEmail) === '') {
            throw new InvalidInvitationException;
        }

        $normalizedInvitedEmail = Str::lower(trim($invitedEmail));
        $now = CarbonImmutable::now();

        if ($actingUser instanceof User) {
            $user = User::query()
                ->whereKey($actingUser->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (Str::lower(trim((string) $user->email)) !== $normalizedInvitedEmail) {
                throw ValidationException::withMessages([
                    'invitation' => __('This invitation was sent to :email. Log out, sign in with that account, then open the invitation link again.', [
                        'email' => $lockedInvitation->maskedEmail(),
                    ]),
                ]);
            }

            $emailWasVerified = $this->verifyContactAndRevokeOtherSessions($user, 'email', $now, $exceptSessionId);

            $isNewAccount = false;
        } else {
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

            $user = new User([
                'name' => $validatedAccount['name'],
                'email' => $normalizedInvitedEmail,
                'password' => $validatedAccount['password'],
            ]);
            $user->email_verified_at = $now;
            $user->save();

            $emailWasVerified = false;
            $isNewAccount = true;
        }

        return $this->runWithSchoolPermissions($school, $user, function () use ($school, $user, $lockedInvitation, $isNewAccount, $emailWasVerified, $now, $ipAddress, $userAgent): array {
            $membership = $isNewAccount
                ? $this->createMembership($school, $user, $now)
                : $this->resolveOrCreateMembershipForExistingUser($school, $user, $now);

            // The joining date entered with the invitation wins; without one, staff joined the day they accepted.
            $staffProfile = new StaffProfile([
                'joined_at' => $lockedInvitation->staff_joined_at?->toDateString() ?? $now->toDateString(),
            ]);
            $staffProfile->school_id = $school->id;
            $staffProfile->membership_id = $membership->id;
            $staffProfile->status = MembershipStatus::Active;
            $staffProfile->save();

            $membership->setRelation('staffProfile', $staffProfile);

            $user->assignRole($lockedInvitation->role->value);
            $lockedInvitation->accept($user, $now);

            $extraProperties = [
                'created_account' => $isNewAccount,
                'membership_id' => $membership->id,
                'staff_profile_id' => $staffProfile->id,
            ];

            if ($emailWasVerified) {
                $extraProperties['verified_unverified_account'] = true;
            }

            if ($isNewAccount) {
                $extraProperties = [...$extraProperties, ...TermsConsent::properties($now, $ipAddress, $userAgent)];
            }

            $this->logInvitationActivity(
                invitation: $lockedInvitation,
                actor: $user,
                event: 'invitation_accepted',
                description: 'Staff invitation accepted',
                extraProperties: $extraProperties,
            );

            return [
                'user' => $user,
                'school' => $school,
                'membership' => $membership,
                'invitation' => $lockedInvitation,
            ];
        });
    }

    /**
     * Resolve or create the school membership for an existing user while blocking existing or disabled staff records.
     */
    private function resolveOrCreateMembershipForExistingUser(School $school, User $user, CarbonImmutable $now): Membership
    {
        $existingMembership = Membership::query()
            ->where('school_id', $school->id)
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->first();

        if (! $existingMembership instanceof Membership) {
            return $this->createMembership($school, $user, $now);
        }

        $existingStaffProfile = StaffProfile::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $school->id)
            ->where('membership_id', $existingMembership->id)
            ->lockForUpdate()
            ->first();

        if ($existingStaffProfile instanceof StaffProfile) {
            if ($existingStaffProfile->isDisabled()) {
                throw ValidationException::withMessages([
                    'invitation' => __('This account was disabled as staff in this school. Ask an Owner or Admin to re-enable them instead.'),
                ]);
            }

            throw ValidationException::withMessages([
                'invitation' => __('A membership already exists for this account in this school.'),
            ]);
        }

        if ($user->staffRoleForSchool($school->id) !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('A membership already exists for this account in this school.'),
            ]);
        }

        if (! $existingMembership->isActive()) {
            $existingMembership->activate();
        }

        return $existingMembership;
    }

    /**
     * Create a new active school membership for the user.
     */
    private function createMembership(School $school, User $user, CarbonImmutable $now): Membership
    {
        $membership = new Membership([
            'joined_at' => $now,
        ]);
        $membership->school_id = $school->id;
        $membership->user_id = $user->id;
        $membership->save();

        return $membership;
    }
}
