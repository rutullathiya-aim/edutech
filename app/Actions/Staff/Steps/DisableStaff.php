<?php

namespace App\Actions\Staff\Steps;

use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\TenantPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Disable a staff profile inside an active locked transaction while preserving non-staff roles (e.g. Parent).
 */
final readonly class DisableStaff
{
    use InteractsWithStaffActions;

    /**
     * Snapshot and strip current-school default-guard staff roles and direct permissions, unassign open-year
     * class-teacher sections in a single UPDATE, disable the staff profile, disable the membership only
     * if zero non-staff roles remain, and write the domain audit entry.
     *
     * @param  Collection<int, Section>  $openAssignedSections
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
        Collection $openAssignedSections,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('DisableStaff must run inside an active database transaction.');
        }

        if ($targetRole === SchoolRole::Owner) {
            $this->ensureOtherActiveOwnerRemains($school, $lockedMembership);
        }

        [
            'removed_roles' => $removedRoles,
            'non_staff_roles' => $nonStaffRoles,
            'revoked_direct_permissions' => $revokedDirectPermissions,
            'cleared_section_ids' => $clearedSectionIds,
        ] = TenantPermissions::runForSchool(
            $school->id,
            [$targetUser],
            static function () use ($actor, $school, $lockedMembership, $lockedProfile, $targetUser, $openAssignedSections): array {
                $guardName = (string) config('auth.defaults.guard', 'web');
                $roleNames = $targetUser->roles
                    ->where('guard_name', $guardName)
                    ->pluck('name')
                    ->filter(static fn (mixed $name): bool => is_string($name))
                    ->unique()
                    ->values()
                    ->all();

                /** @var list<string> $removedStaffRoles */
                $removedStaffRoles = [];
                /** @var list<SchoolRole> $remainingNonStaffRoleCases */
                $remainingNonStaffRoleCases = [];
                /** @var list<string> $unknownRoles */
                $unknownRoles = [];

                foreach ($roleNames as $roleName) {
                    $schoolRole = SchoolRole::tryFrom($roleName);

                    if ($schoolRole === null) {
                        $unknownRoles[] = $roleName;

                        continue;
                    }

                    if ($schoolRole->isStaff()) {
                        $removedStaffRoles[] = $schoolRole->value;
                    } else {
                        $remainingNonStaffRoleCases[] = $schoolRole;
                    }
                }

                if ($unknownRoles !== []) {
                    throw ValidationException::withMessages([
                        'membership' => __('This account holds unrecognized role assignments and cannot be disabled automatically.'),
                    ]);
                }

                if ($removedStaffRoles === []) {
                    throw ValidationException::withMessages([
                        'membership' => __('This staff member has no active staff role to disable.'),
                    ]);
                }

                usort(
                    $remainingNonStaffRoleCases,
                    static fn (SchoolRole $first, SchoolRole $second): int => $second->rank() <=> $first->rank(),
                );

                /** @var list<string> $nonStaffRoles */
                $nonStaffRoles = array_map(
                    static fn (SchoolRole $schoolRole): string => $schoolRole->value,
                    $remainingNonStaffRoleCases,
                );

                $targetUser->removeRole(...$removedStaffRoles);

                /** @var list<string> $revokedDirectPermissions */
                $revokedDirectPermissions = $targetUser->getDirectPermissions()
                    ->where('guard_name', $guardName)
                    ->pluck('name')
                    ->filter(static fn (mixed $name): bool => is_string($name))
                    ->unique()
                    ->values()
                    ->all();

                if ($revokedDirectPermissions !== []) {
                    $targetUser->revokePermissionTo($revokedDirectPermissions);
                }

                /** @var list<string> $clearedSectionIds */
                $clearedSectionIds = [];

                if ($openAssignedSections->isNotEmpty()) {
                    foreach ($openAssignedSections as $section) {
                        $clearedSectionIds[] = $section->id;
                    }

                    // Single batched update avoids per-section Section::booted() academic_years N+1 queries inside the lock.
                    Section::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $school->id)
                        ->whereIn('id', $clearedSectionIds)
                        ->update([
                            'class_teacher_user_id' => null,
                            'updated_at' => CarbonImmutable::now(),
                        ]);

                    foreach ($openAssignedSections as $section) {
                        activity('section')
                            ->causedBy($actor)
                            ->performedOn($section)
                            ->event('class_teacher_assigned')
                            ->withProperties([
                                'section_id' => $section->id,
                                'academic_year_id' => $section->academic_year_id,
                                'old_class_teacher_user_id' => $targetUser->id,
                                'new_class_teacher_user_id' => null,
                            ])
                            ->log("Unassigned class teacher for section {$section->name}");
                    }
                }

                $lockedProfile->disable($removedStaffRoles);

                if ($nonStaffRoles === [] && $lockedMembership->isActive()) {
                    $lockedMembership->disable();
                }

                $lockedMembership->setRelation('staffProfile', $lockedProfile);

                return [
                    'removed_roles' => $removedStaffRoles,
                    'non_staff_roles' => $nonStaffRoles,
                    'revoked_direct_permissions' => $revokedDirectPermissions,
                    'cleared_section_ids' => $clearedSectionIds,
                ];
            },
            alwaysClearRelations: false,
        );

        $properties = [
            'removed_roles' => $removedRoles,
            'membership_id' => $lockedMembership->id,
            'staff_profile_id' => $lockedProfile->id,
            'target_user_id' => $lockedMembership->user_id,
            'role' => $targetRole->value,
            'actor_id' => $actor->id,
        ];

        if ($revokedDirectPermissions !== []) {
            $properties['revoked_direct_permissions'] = $revokedDirectPermissions;
        }

        if ($clearedSectionIds !== []) {
            $properties['cleared_section_ids'] = $clearedSectionIds;
        }

        if ($nonStaffRoles !== []) {
            $properties['non_staff_roles'] = $nonStaffRoles;
        }

        activity('staff')
            ->causedBy($actor)
            ->performedOn($lockedMembership)
            ->event('membership_disabled')
            ->withProperties($properties)
            ->log('Staff membership disabled');
    }
}
