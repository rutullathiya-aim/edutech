<?php

namespace App\Actions\Staff\Steps;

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
 * Re-enable a disabled staff profile or disabled membership inside an active locked transaction.
 */
final readonly class EnableStaff
{
    /**
     * Restore snapshotted staff roles to Spatie for the school, activate the staff profile and membership, and log the event.
     *
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        School $school,
        Membership $lockedMembership,
        StaffProfile $lockedProfile,
        User $targetUser,
        SchoolRole $targetRole,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('EnableStaff must run inside an active database transaction.');
        }

        $rolesToRestore = [];

        if ($lockedProfile->isDisabled()) {
            foreach ($lockedProfile->disabled_roles ?? [] as $roleName) {
                if (! is_string($roleName)) {
                    continue;
                }

                $schoolRole = SchoolRole::tryFrom($roleName);

                if ($schoolRole !== null && $schoolRole->isStaff() && ! in_array($schoolRole->value, $rolesToRestore, true)) {
                    $rolesToRestore[] = $schoolRole->value;
                }
            }

            if ($rolesToRestore === []) {
                throw ValidationException::withMessages([
                    'membership' => __('This staff member has no saved staff role to restore.'),
                ]);
            }
        }

        $restoredRoles = TenantPermissions::runForSchool(
            $school->id,
            [$targetUser],
            static function () use ($lockedMembership, $lockedProfile, $targetUser, $rolesToRestore): array {
                $missingRoles = [];

                if ($rolesToRestore !== []) {
                    $guardName = (string) config('auth.defaults.guard', 'web');
                    $existingRoleNames = $targetUser->roles
                        ->where('guard_name', $guardName)
                        ->pluck('name')
                        ->filter(static fn (mixed $name): bool => is_string($name))
                        ->all();

                    $missingRoles = array_values(array_diff($rolesToRestore, $existingRoleNames));

                    if ($missingRoles !== []) {
                        $targetUser->assignRole(...$missingRoles);
                    }
                }

                if ($lockedProfile->isDisabled()) {
                    $lockedProfile->activate();
                }

                if ($lockedMembership->isDisabled()) {
                    $lockedMembership->activate();
                }

                $lockedMembership->setRelation('staffProfile', $lockedProfile);

                return $missingRoles;
            },
            alwaysClearRelations: false,
        );

        activity('staff')
            ->causedBy($actor)
            ->performedOn($lockedMembership)
            ->event('membership_enabled')
            ->withProperties([
                'restored_roles' => $restoredRoles,
                'membership_id' => $lockedMembership->id,
                'staff_profile_id' => $lockedProfile->id,
                'target_user_id' => $lockedMembership->user_id,
                'role' => $targetRole->value,
                'actor_id' => $actor->id,
            ])
            ->log('Staff membership re-enabled');
    }
}
