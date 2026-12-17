<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Actions\Staff\Concerns\InteractsWithStaffMemberships;
use App\Actions\Staff\Concerns\ValidatesStaffPayload;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing staff membership (role change, enable/disable) for the active school.
 *
 * @phpstan-import-type StaffInput from ValidatesStaffPayload
 */
class UpdateStaff
{
    use InteractsWithStaffActions, InteractsWithStaffMemberships, ValidatesStaffPayload;

    /**
     * Authorize, lock the school and membership rows, enforce rules, and update the staff membership.
     *
     * @param  StaffInput  $input
     *
     * @throws ModelNotFoundException<Membership>
     */
    public function handle(User $actor, Membership $membership, array $input): Membership
    {
        $school = CurrentSchool::getOrFail();

        if ($membership->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Membership::class, [$membership->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $membership);

        /** @var array{membership: Membership, was_saved: bool} $result */
        $result = $this->transactionWithBackoff(function () use ($actor, $school, $membership, $input): array {
            $this->lockSchool($school->id);
            $lockedMembership = $this->lockMembership($school->id, $membership->id);
            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedMembership);

            $this->ensureExpectedVersion($lockedMembership, $input['expected_version'] ?? null);

            $lockedMembership->loadMissing(['user:id,name,email', 'user.roles']);
            $targetUser = User::query()
                ->whereKey($lockedMembership->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            $targetUser->unsetRelation('roles');
            $targetUser->unsetRelation('permissions');

            $oldRole = $targetUser->staffRoleForSchool($school->id);
            $oldStatus = $lockedMembership->status;

            ['role' => $targetRole, 'status' => $targetStatus] = $this->resolveTargetUpdate(
                $actor,
                $school,
                $lockedMembership,
                $input,
                $oldRole,
                $oldStatus,
            );

            $wasSaved = false;

            if ($targetRole !== $oldRole) {
                $this->applyRoleChange($actor, $school, $lockedMembership, $targetUser, $oldRole, $targetRole);
                $wasSaved = true;
            }

            if ($lockedMembership->isActive() && $targetStatus === MembershipStatus::Active) {
                $wasSaved = $this->applyEmploymentDetails($school, $lockedMembership, $input) || $wasSaved;
            }

            if ($targetStatus !== $oldStatus) {
                $wasSaved = $this->applyStatusChange($actor, $school, $lockedMembership, $targetRole, $targetStatus) || $wasSaved;
            }

            return [
                'membership' => $lockedMembership,
                'was_saved' => $wasSaved,
            ];
        });

        return $result['was_saved'] ? $result['membership']->refresh() : $result['membership'];
    }

    /**
     * Normalize, validate, and resolve the target role and status for the locked membership.
     *
     * @param  StaffInput  $input
     * @return array{role: SchoolRole, status: MembershipStatus}
     *
     * @throws ValidationException
     */
    private function resolveTargetUpdate(
        User $actor,
        School $school,
        Membership $lockedMembership,
        array $input,
        ?SchoolRole $oldRole,
        MembershipStatus $oldStatus,
    ): array {
        $normalized = $this->normalizeStaffInput($input, isCreating: false, defaultStatus: $oldStatus->value);

        if ($lockedMembership->isDisabled()) {
            return $this->resolveDisabledTargetUpdate($input, $normalized, $oldRole, $oldStatus);
        }

        $roleProvided = array_key_exists('role', $input) && $normalized['role'] !== null && $normalized['role'] !== '';
        $roleChanged = $roleProvided && $normalized['role'] !== $oldRole?->value;

        if ($roleChanged) {
            $actorStaffRole = $actor->staffRoleForSchool($school->id);
            $assignableRoles = $actorStaffRole !== null ? SchoolRole::assignableBy($actorStaffRole) : [];

            return $this->validateNormalizedUpdateStaffPayload(
                $normalized,
                assignableRoles: $assignableRoles,
                schoolId: $school->id,
                allowDisabled: true,
            );
        }

        if ($oldRole === null) {
            throw ValidationException::withMessages([
                'role' => __('Unable to determine current staff role.'),
            ]);
        }

        $statusValidated = $this->validateNormalizedStaffStatus($normalized['status'], allowDisabled: true);

        return [
            'role' => $oldRole,
            'status' => $statusValidated['status'],
        ];
    }

    /**
     * Validate edits targeting a disabled membership (only re-activation without role changes is permitted).
     *
     * @param  StaffInput  $input
     * @param  array{role: mixed, status: mixed}  $normalized
     * @return array{role: SchoolRole, status: MembershipStatus}
     *
     * @throws ValidationException
     */
    private function resolveDisabledTargetUpdate(
        array $input,
        array $normalized,
        ?SchoolRole $oldRole,
        MembershipStatus $oldStatus,
    ): array {
        $statusValidated = $this->validateNormalizedStaffStatus($normalized['status'], allowDisabled: true);

        $rawRole = array_key_exists('role', $input) && is_string($input['role']) ? trim($input['role']) : null;
        $roleChanged = $rawRole !== null && $rawRole !== '' && $rawRole !== $oldRole?->value;

        if ($statusValidated['status'] !== MembershipStatus::Active || $roleChanged) {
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
        ];
    }

    /**
     * Validate and apply school-owned employment updates (Staff ID, joining date) on an active membership.
     *
     * @param  StaffInput  $input
     */
    private function applyEmploymentDetails(School $school, Membership $lockedMembership, array $input): bool
    {
        $rules = [];
        $candidate = [];

        if (array_key_exists('staff_code', $input)) {
            $rules['staff_code'] = $this->staffCodeRules($school->id, $lockedMembership->id);
            $candidate['staff_code'] = is_string($input['staff_code'])
                ? Str::upper(trim($input['staff_code']))
                : $input['staff_code'];
        }

        if (array_key_exists('joined_at', $input)) {
            $rules['joined_at'] = $this->staffJoinedAtRules();
            $candidate['joined_at'] = is_string($input['joined_at'])
                ? trim($input['joined_at'])
                : $input['joined_at'];
        }

        if ($rules === []) {
            return false;
        }

        /** @var array{staff_code?: string, joined_at?: string} $validated */
        $validated = Validator::make(
            $candidate,
            $rules,
            $this->staffValidationMessages(),
            $this->staffValidationAttributes(),
        )->validate();

        $dirty = false;

        if (array_key_exists('staff_code', $validated) && $validated['staff_code'] !== $lockedMembership->staff_code) {
            $lockedMembership->staff_code = $validated['staff_code'];
            $dirty = true;
        }

        if (array_key_exists('joined_at', $validated)) {
            $normalizedDate = CarbonImmutable::parse($validated['joined_at'], IndianDate::TIMEZONE)->toDateString();
            $currentDate = $lockedMembership->joined_at->timezone(IndianDate::TIMEZONE)->toDateString();

            if ($normalizedDate !== $currentDate) {
                $lockedMembership->joined_at = CarbonImmutable::parse($normalizedDate, IndianDate::TIMEZONE)->startOfDay()->utc();
                $dirty = true;
            }
        }

        if ($dirty) {
            $lockedMembership->save();
        }

        return $dirty;
    }

    /**
     * Replace the target user's current-school staff role and record the domain audit entry.
     */
    private function applyRoleChange(
        User $actor,
        School $school,
        Membership $lockedMembership,
        User $targetUser,
        ?SchoolRole $oldRole,
        SchoolRole $targetRole,
    ): void {
        if ($oldRole === SchoolRole::Owner) {
            $this->ensureOtherActiveOwnerRemains($school, $lockedMembership);
        }

        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($school->id);

        try {
            $targetUser->unsetRelation('roles');
            $targetUser->unsetRelation('permissions');

            foreach (SchoolRole::staffCases() as $staffRole) {
                if ($targetUser->hasRole($staffRole->value)) {
                    $targetUser->removeRole($staffRole->value);
                }
            }

            $targetUser->assignRole($targetRole->value);
            $targetUser->unsetRelation('roles');
            $targetUser->unsetRelation('permissions');
        } finally {
            setPermissionsTeamId($previousTeamId);
        }

        activity('staff')
            ->causedBy($actor)
            ->performedOn($lockedMembership)
            ->event('role_changed')
            ->withProperties([
                'old_role' => $oldRole?->value,
                'new_role' => $targetRole->value,
                'membership_id' => $lockedMembership->id,
                'target_user_id' => $targetUser->id,
                'actor_id' => $actor->id,
            ])
            ->log('Staff role changed');
    }

    /**
     * Apply the target active or disabled lifecycle transition inside withoutModelLogging() and log its domain event.
     */
    private function applyStatusChange(
        User $actor,
        School $school,
        Membership $lockedMembership,
        SchoolRole $targetRole,
        MembershipStatus $targetStatus,
    ): bool {
        if ($targetStatus === MembershipStatus::Active && ! $lockedMembership->isActive()) {
            $this->withoutModelLogging($lockedMembership, static function () use ($lockedMembership): void {
                $lockedMembership->activate();
            });

            $this->logStatusChangeActivity($actor, $lockedMembership, $targetRole, 'membership_enabled', 'Staff membership re-enabled');

            return true;
        }

        if ($targetStatus === MembershipStatus::Disabled && $lockedMembership->isActive()) {
            if ($targetRole === SchoolRole::Owner) {
                $this->ensureOtherActiveOwnerRemains($school, $lockedMembership);
            }

            $this->withoutModelLogging($lockedMembership, static function () use ($lockedMembership): void {
                $lockedMembership->disable();
            });

            $this->logStatusChangeActivity($actor, $lockedMembership, $targetRole, 'membership_disabled', 'Staff membership disabled');

            return true;
        }

        return false;
    }

    /**
     * Write the domain activity log entry for enabling or disabling a staff membership.
     */
    private function logStatusChangeActivity(
        User $actor,
        Membership $lockedMembership,
        SchoolRole $role,
        string $event,
        string $description,
    ): void {
        activity('staff')
            ->causedBy($actor)
            ->performedOn($lockedMembership)
            ->event($event)
            ->withProperties([
                'membership_id' => $lockedMembership->id,
                'target_user_id' => $lockedMembership->user_id,
                'role' => $role->value,
                'actor_id' => $actor->id,
            ])
            ->log($description);
    }

    /**
     * Reject stale UI saves when another session already modified this membership.
     *
     * @throws ValidationException
     */
    private function ensureExpectedVersion(Membership $lockedMembership, mixed $expectedVersion): void
    {
        if ($expectedVersion === null || $expectedVersion === '') {
            return;
        }

        if (! is_string($expectedVersion) || ! hash_equals($lockedMembership->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'membership' => __('This staff member was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }
}
