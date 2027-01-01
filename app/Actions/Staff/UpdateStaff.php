<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Actions\Staff\Concerns\ValidatesStaffPayload;
use App\Actions\Staff\Steps\ChangeStaffRole;
use App\Actions\Staff\Steps\DisableStaff;
use App\Actions\Staff\Steps\EnableStaff;
use App\Actions\Staff\Steps\RevokeOutgoingInvitations;
use App\Actions\Staff\Steps\UpdateStaffEmploymentDetails;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\TenantPermissions;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Orchestrate updates to an existing staff membership (role change, employment details, enable/disable).
 *
 * Delegates mutation workflows to focused collaborators inside a single canonical lock transaction:
 * UpdateStaffEmploymentDetails (runs before role changes so unique violations never fire Spatie role events),
 * ChangeStaffRole, DisableStaff, EnableStaff, and RevokeOutgoingInvitations.
 *
 * @phpstan-import-type StaffInput from ValidatesStaffPayload
 */
class UpdateStaff
{
    use InteractsWithStaffActions, ValidatesStaffPayload;

    public function __construct(
        private readonly UpdateStaffEmploymentDetails $updateEmploymentDetails,
        private readonly ChangeStaffRole $changeStaffRole,
        private readonly DisableStaff $disableStaff,
        private readonly EnableStaff $enableStaff,
        private readonly RevokeOutgoingInvitations $revokeOutgoingInvitations,
    ) {}

    /**
     * Authorize, lock school/resources in canonical order, verify optimistic concurrency, validate inputs, and delegate the update.
     *
     * @param  StaffInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|User|Membership|StaffProfile>
     * @throws ValidationException
     */
    public function handle(User $actor, Membership $membership, array $input): Membership
    {
        $school = CurrentSchool::getOrFail();

        // Enforce StaffManage (403) in the active school before checking tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Membership::class);

        if ($membership->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Membership::class, [$membership->id]);
        }

        // Staff may edit their own employment details only; their own role and status stay with someone above them.
        $isSelfUpdate = $membership->user_id === $actor->id;
        $ability = $isSelfUpdate ? 'updateEmploymentDetails' : 'update';

        $this->authorizeFreshMembershipUpdate($actor, $school, $membership, $ability);

        $isDisablingIntent = ! $isSelfUpdate
            && is_string($input['status'] ?? null)
            && trim($input['status']) === MembershipStatus::Disabled->value;

        return $this->transactionWithBackoff(function () use ($actor, $school, $membership, $input, $isSelfUpdate, $ability, $isDisablingIntent): Membership {
            $targetUser = null;

            return TenantPermissions::runForSchool(
                $school->id,
                [$actor],
                function () use ($actor, $school, $membership, $input, $isSelfUpdate, $ability, $isDisablingIntent, &$targetUser): Membership {
                    [
                        'user' => $targetUser,
                        'membership' => $lockedMembership,
                        'staffProfile' => $lockedProfile,
                        'openAssignedSections' => $openAssignedSections,
                        'sentOpenInvitations' => $sentOpenInvitations,
                    ] = $this->lockUserAndMembershipForUpdate(
                        $actor,
                        $membership,
                        $school,
                        lockOpenAssignedSections: $isDisablingIntent,
                        ability: $ability,
                    );

                    try {
                        $this->ensureExpectedVersion($lockedProfile, $targetUser, $lockedMembership, $input['expected_version'] ?? null);

                        $oldRole = $lockedProfile->displayRole($targetUser);

                        if ($isSelfUpdate) {
                            $this->ensureSelfUpdateKeepsRoleAndStatus($input, $oldRole);
                        }
                        $isEffectivelyActive = $lockedMembership->isEffectivelyActiveStaff();
                        $effectiveOldStatus = $isEffectivelyActive ? MembershipStatus::Active : MembershipStatus::Disabled;

                        [
                            'role' => $targetRole,
                            'status' => $targetStatus,
                            'should_replace_role' => $shouldReplaceRole,
                        ] = $this->resolveTargetUpdate(
                            $actor,
                            $school,
                            $lockedProfile,
                            $targetUser,
                            $input,
                            $oldRole,
                            $effectiveOldStatus,
                            $isEffectivelyActive,
                        );

                        $validatedEmployment = $isEffectivelyActive && $targetStatus === MembershipStatus::Active
                            ? $this->updateEmploymentDetails->validate($school, $lockedProfile, $input)
                            : [];

                        $employmentChanges = $this->updateEmploymentDetails->resolveChanges($lockedProfile, $validatedEmployment);
                        $statusChanging = $targetStatus !== $effectiveOldStatus;
                        $profileWillBeSaved = $employmentChanges !== []
                            || ($targetStatus === MembershipStatus::Disabled && $lockedProfile->isActive())
                            || ($targetStatus === MembershipStatus::Active && $lockedProfile->isDisabled());

                        // Persist employment edits before role replacement so DB uniqueness errors never fire Spatie role events.
                        if ($employmentChanges !== []) {
                            $this->updateEmploymentDetails->handle($actor, $lockedMembership, $lockedProfile, $employmentChanges);
                        }

                        if ($shouldReplaceRole) {
                            $this->changeStaffRole->handle(
                                $actor,
                                $school,
                                $lockedMembership,
                                $lockedProfile,
                                $targetUser,
                                $oldRole,
                                $targetRole,
                                touchProfile: ! $profileWillBeSaved,
                            );
                        }

                        if ($statusChanging) {
                            if ($targetStatus === MembershipStatus::Active) {
                                $this->enableStaff->handle(
                                    $actor,
                                    $school,
                                    $lockedMembership,
                                    $lockedProfile,
                                    $targetUser,
                                    $targetRole,
                                );
                            } elseif ($lockedProfile->isActive()) {
                                $this->disableStaff->handle(
                                    $actor,
                                    $school,
                                    $lockedMembership,
                                    $lockedProfile,
                                    $targetUser,
                                    $targetRole,
                                    $openAssignedSections,
                                );
                            }
                        }

                        $this->revokeOutgoingInvitations->handle(
                            $actor,
                            $sentOpenInvitations,
                            remainingRole: $targetStatus === MembershipStatus::Active ? $targetRole : null,
                        );

                        return $lockedMembership;
                    } finally {
                        TenantPermissions::clearCachedRelations([$targetUser]);
                    }
                },
            );
        });
    }

    /**
     * Authorize updating a membership without relying on potentially stale in-memory relations.
     *
     * Fails fast before the school row lock, matching UpdateAcademicYear; lockUserAndMembershipForUpdate()
     * repeats the authoritative check against the locked rows.
     *
     * @param  'update'|'updateEmploymentDetails'  $ability
     *
     * @throws AuthorizationException
     */
    private function authorizeFreshMembershipUpdate(User $actor, School $school, Membership $membership, string $ability): void
    {
        $target = clone $membership;
        $target->unsetRelation('staffProfile');
        $target->unsetRelation('user');

        $this->authorizeForSchool($actor, $school->id, $ability, $target);
    }

    /**
     * Refuse a change to the actor's own role or status, leaving their own employment details editable.
     *
     * The staff modal never sends role or status for the actor's own record, so this only stops tampered requests.
     *
     * @param  StaffInput  $input
     *
     * @throws AuthorizationException
     */
    private function ensureSelfUpdateKeepsRoleAndStatus(array $input, ?SchoolRole $currentRole): void
    {
        $normalized = $this->normalizeUpdateStaffInput($input, defaultStatus: MembershipStatus::Active->value);
        $roleChanged = $normalized['role'] !== null && $normalized['role'] !== '' && $normalized['role'] !== $currentRole?->value;

        if ($roleChanged || $normalized['status'] !== MembershipStatus::Active->value) {
            throw new AuthorizationException(__('You cannot change your own role or status.'));
        }
    }

    /**
     * Normalize, validate, and resolve the target role and status for the locked staff membership.
     *
     * @param  StaffInput  $input
     * @return array{role: SchoolRole, status: MembershipStatus, should_replace_role: bool}
     *
     * @throws ValidationException
     */
    private function resolveTargetUpdate(
        User $actor,
        School $school,
        StaffProfile $lockedProfile,
        User $targetUser,
        array $input,
        ?SchoolRole $oldRole,
        MembershipStatus $effectiveOldStatus,
        bool $isEffectivelyActive,
    ): array {
        $normalized = $this->normalizeUpdateStaffInput($input, defaultStatus: $effectiveOldStatus->value);

        if (! $isEffectivelyActive) {
            return $this->resolveDisabledTargetUpdate($input, $normalized, $lockedProfile, $oldRole);
        }

        $statusValidated = $this->validateNormalizedStaffStatus($normalized['status'], allowDisabled: true);

        // Disabling intentionally locks role and employment inputs in the modal, so any stale or
        // untouched values submitted alongside status=disabled are ignored during deactivation.
        if ($statusValidated['status'] === MembershipStatus::Disabled) {
            if ($oldRole === null) {
                throw ValidationException::withMessages([
                    'role' => __('Unable to determine current staff role.'),
                ]);
            }

            return [
                'role' => $oldRole,
                'status' => MembershipStatus::Disabled,
                'should_replace_role' => false,
            ];
        }

        $roleProvided = array_key_exists('role', $input) && $normalized['role'] !== null && $normalized['role'] !== '';
        $roleChanged = $roleProvided && $normalized['role'] !== $oldRole?->value;
        $hasDuplicateStaffRoles = $roleProvided && $this->hasMultipleStaffRoles($targetUser);

        if ($roleChanged || $hasDuplicateStaffRoles) {
            $actorStaffRole = $actor->staffRoleForSchool($school->id);
            $assignableRoles = $actorStaffRole !== null ? SchoolRole::assignableBy($actorStaffRole) : [];

            $validated = $this->validateNormalizedUpdateStaffPayload(
                $normalized,
                assignableRoles: $assignableRoles,
                allowDisabled: true,
            );

            return [
                ...$validated,
                'should_replace_role' => true,
            ];
        }

        if ($oldRole === null) {
            throw ValidationException::withMessages([
                'role' => __('Unable to determine current staff role.'),
            ]);
        }

        return [
            'role' => $oldRole,
            'status' => $statusValidated['status'],
            'should_replace_role' => false,
        ];
    }

    /**
     * Validate edits targeting a disabled or split-brain staff member (only re-activation without other edits is permitted).
     *
     * @param  StaffInput  $input
     * @param  array{role: mixed, status: mixed}  $normalized
     * @return array{role: SchoolRole, status: MembershipStatus, should_replace_role: bool}
     *
     * @throws ValidationException
     */
    private function resolveDisabledTargetUpdate(
        array $input,
        array $normalized,
        StaffProfile $lockedProfile,
        ?SchoolRole $oldRole,
    ): array {
        $statusValidated = $this->validateNormalizedStaffStatus($normalized['status'], allowDisabled: true);

        $roleChanged = false;

        if (array_key_exists('role', $input) && $input['role'] !== null) {
            if (! is_string($input['role'])) {
                $roleChanged = true;
            } else {
                $rawRole = trim($input['role']);
                $roleChanged = $rawRole !== '' && $rawRole !== $oldRole?->value;
            }
        }

        $employmentChanged = false;

        if (array_key_exists('staff_code', $input) && $input['staff_code'] !== null) {
            if (! is_string($input['staff_code'])) {
                $employmentChanged = true;
            } else {
                $rawCode = StaffProfile::normalizeStaffCode($input['staff_code']);
                $employmentChanged = $rawCode !== '' && $rawCode !== $lockedProfile->staff_code;
            }
        }

        if (array_key_exists('joined_at', $input) && $input['joined_at'] !== null) {
            if (! is_string($input['joined_at'])) {
                $employmentChanged = true;
            } else {
                $rawJoinedAt = trim($input['joined_at']);
                $employmentChanged = $employmentChanged
                    || ($rawJoinedAt !== '' && $rawJoinedAt !== $lockedProfile->joined_at->toDateString());
            }
        }

        $employmentChanged = $employmentChanged || $this->updateEmploymentDetails->detailsDifferFromProfile($lockedProfile, $input);

        if ($statusValidated['status'] !== MembershipStatus::Active || $roleChanged || $employmentChanged) {
            throw ValidationException::withMessages([
                'membership' => __('A disabled staff member can only be re-enabled. Other changes are not allowed.'),
            ]);
        }

        if ($oldRole === null) {
            throw ValidationException::withMessages([
                'membership' => __('Unable to determine current role for re-activation.'),
            ]);
        }

        return [
            'role' => $oldRole,
            'status' => MembershipStatus::Active,
            'should_replace_role' => false,
        ];
    }

    /**
     * Determine whether the loaded user currently holds more than one distinct default-guard staff role in the active school team.
     */
    private function hasMultipleStaffRoles(User $targetUser): bool
    {
        $staffRoleValues = SchoolRole::staffValues();
        $guardName = (string) config('auth.defaults.guard', 'web');

        return $targetUser->roles
            ->where('guard_name', $guardName)
            ->pluck('name')
            ->filter(static fn (mixed $name): bool => is_string($name) && in_array($name, $staffRoleValues, true))
            ->unique()
            ->count() > 1;
    }

    /**
     * Require and verify the optimistic-concurrency version token so callers cannot silently overwrite concurrent edits.
     *
     * @throws ValidationException
     */
    private function ensureExpectedVersion(
        StaffProfile $lockedProfile,
        User $targetUser,
        Membership $lockedMembership,
        mixed $expectedVersion,
    ): void {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'membership' => __('A valid version token is required to update this staff member.'),
            ]);
        }

        if (! hash_equals($lockedProfile->versionToken($targetUser, $lockedMembership), $expectedVersion)) {
            throw ValidationException::withMessages([
                'membership' => __('This staff member was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }
}
