<?php

namespace App\Actions\Staff\Steps;

use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\TenantPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Replace a staff member's current-school staff role inside an active locked transaction.
 */
final readonly class ChangeStaffRole
{
    use InteractsWithStaffActions;

    /**
     * Replace the target user's default-guard staff role for the school, bump staff_profiles.updated_at when needed, and log the change.
     */
    public function handle(
        User $actor,
        School $school,
        Membership $lockedMembership,
        StaffProfile $lockedProfile,
        User $targetUser,
        ?SchoolRole $oldRole,
        SchoolRole $targetRole,
        bool $touchProfile = true,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('ChangeStaffRole must run inside an active database transaction.');
        }

        $changed = TenantPermissions::runForSchool(
            $school->id,
            [$targetUser],
            function () use ($school, $lockedMembership, $lockedProfile, $targetUser, $targetRole, $touchProfile): bool {
                $staffRoleValues = SchoolRole::staffValues();
                $guardName = (string) config('auth.defaults.guard', 'web');
                $currentRoleNames = $targetUser->roles
                    ->where('guard_name', $guardName)
                    ->pluck('name')
                    ->filter(static fn (mixed $name): bool => is_string($name))
                    ->unique()
                    ->values()
                    ->all();

                $rolesToRemove = array_values(array_filter(
                    $currentRoleNames,
                    static fn (string $name): bool => in_array($name, $staffRoleValues, true) && $name !== $targetRole->value,
                ));

                $unknownRoles = array_values(array_filter(
                    $currentRoleNames,
                    static fn (string $name): bool => SchoolRole::tryFrom($name) === null,
                ));

                if ($unknownRoles !== []) {
                    throw ValidationException::withMessages([
                        'membership' => __('This account holds unrecognized role assignments and cannot be updated automatically.'),
                    ]);
                }

                $shouldAssignTarget = ! in_array($targetRole->value, $currentRoleNames, true);

                if ($rolesToRemove === [] && ! $shouldAssignTarget) {
                    return false;
                }

                if (in_array(SchoolRole::Owner->value, $rolesToRemove, true)) {
                    $this->ensureOtherActiveOwnerRemains($school, $lockedMembership);
                }

                // Use targeted role mutations so other-guard roles are never wiped and Parent never fires spurious detach/attach events.
                if ($rolesToRemove !== []) {
                    $targetUser->removeRole(...$rolesToRemove);
                }

                if ($shouldAssignTarget) {
                    $targetUser->assignRole($targetRole->value);
                }

                if ($touchProfile) {
                    $lockedProfile->touch();
                }

                $lockedMembership->setRelation('staffProfile', $lockedProfile);

                return true;
            },
            alwaysClearRelations: false,
        );

        if (! $changed) {
            return;
        }

        activity('staff')
            ->causedBy($actor)
            ->performedOn($lockedMembership)
            ->event('role_changed')
            ->withProperties([
                'old_role' => $oldRole?->value,
                'new_role' => $targetRole->value,
                'membership_id' => $lockedMembership->id,
                'staff_profile_id' => $lockedProfile->id,
                'target_user_id' => $lockedMembership->user_id,
                'actor_id' => $actor->id,
            ])
            ->log('Staff role changed');
    }
}
