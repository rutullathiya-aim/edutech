<?php

namespace App\Actions\Staff\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\AcademicYear;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking and membership transition helpers for staff actions.
 *
 * Canonical lock order across modules:
 * school -> academic_year -> section -> invitation (when applicable) -> user -> membership(s) -> staff profile -> staff_code_sequences.
 * Take the initial school lock before the first plain read: on MySQL the first plain read in a
 * transaction fixes the snapshot that later plain reads see, so reading earlier would hide rows
 * other transactions committed while this one waited for a lock. Later locking reads after plain
 * reads remain safe because locking reads always inspect the latest committed rows.
 */
trait InteractsWithStaffActions
{
    use InteractsWithTenantActions;

    /**
     * Lock the school, optional open class-teacher sections, the target's open sent staff invitations, target user,
     * actor and target memberships, and staff profile in canonical order, then authorize the given MembershipPolicy ability.
     *
     * Locking open assigned sections before user/membership when disabling matches AssignClassTeacher's
     * `academic_year -> section -> membership` order so deadlock safety does not rely solely on `lockSchool()`.
     *
     * @param  'update'|'updateEmploymentDetails'  $ability
     * @return array{school: School, user: User, membership: Membership, staffProfile: StaffProfile, openAssignedSections: Collection<int, Section>, sentOpenInvitations: Collection<int, Invitation>}
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|User|Membership|StaffProfile>
     */
    protected function lockUserAndMembershipForUpdate(
        User $actor,
        Membership $membership,
        School $school,
        bool $lockOpenAssignedSections = false,
        string $ability = 'update',
    ): array {
        if ($membership->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Membership::class, [$membership->id]);
        }

        $lockedSchool = $this->lockSchool($school->id);

        /** @var Collection<int, Section> $openAssignedSections */
        $openAssignedSections = new Collection;

        if ($lockOpenAssignedSections) {
            $lockedOpenYearIds = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereNull('closed_at')
                ->whereExists(static function (QueryBuilder $query) use ($lockedSchool, $membership): void {
                    $query->selectRaw('1')
                        ->from('sections')
                        ->whereColumn('sections.academic_year_id', 'academic_years.id')
                        ->where('sections.school_id', $lockedSchool->id);

                    Section::whereClassTeacher($query, $membership->user_id);
                })
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($lockedOpenYearIds !== []) {
                $openAssignedSections = Section::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->forClassTeacher($membership->user_id)
                    ->whereIn('academic_year_id', $lockedOpenYearIds)
                    ->lockForUpdate()
                    ->get(['id', 'school_id', 'academic_year_id', 'name', 'class_teacher_user_id']);
            }
        }

        // Invitations precede the user row in the canonical lock order; RevokeOutgoingInvitations consumes them.
        $sentOpenInvitations = Invitation::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $lockedSchool->id)
            ->where('invited_by', $membership->user_id)
            ->open()
            ->forStaff()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $targetUser = User::query()
            ->whereKey($membership->user_id)
            ->lockForUpdate()
            ->firstOrFail();

        ['target' => $lockedMembership] = $this->lockActorAndTargetMemberships($actor, $lockedSchool->id, $targetUser->id);

        if (! $lockedMembership instanceof Membership || $lockedMembership->id !== $membership->id) {
            throw (new ModelNotFoundException)->setModel(Membership::class, [$membership->id]);
        }

        $lockedProfile = StaffProfile::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $lockedSchool->id)
            ->where('membership_id', $lockedMembership->id)
            ->lockForUpdate()
            ->firstOrFail();

        $targetUser->unsetRelation('roles');
        $targetUser->unsetRelation('permissions');

        $lockedMembership->setRelation('user', $targetUser);
        $lockedMembership->setRelation('staffProfile', $lockedProfile);

        $this->authorizeForSchool($actor, $lockedSchool->id, $ability, $lockedMembership);

        return [
            'school' => $lockedSchool,
            'user' => $targetUser,
            'membership' => $lockedMembership,
            'staffProfile' => $lockedProfile,
            'openAssignedSections' => $openAssignedSections,
            'sentOpenInvitations' => $sentOpenInvitations,
        ];
    }

    /**
     * Lock any existing user matching the invited email.
     *
     * Must be invoked before {@see lockActorAndTargetMemberships()} to preserve canonical lock order:
     * school -> invitation -> user -> membership(s) -> staff profile.
     */
    protected function lockExistingUserForStaffInvite(string $normalizedEmail): ?User
    {
        return User::query()
            ->where('email', Str::lower(trim($normalizedEmail)))
            ->lockForUpdate()
            ->first();
    }

    /**
     * Lock the existing user's staff profile in the school and reject existing staff records.
     *
     * Pass the user's school membership as locked by {@see lockActorAndTargetMemberships()}.
     * Memberships with no staff profile (e.g. Parent-only or zero-role disabled guardian memberships)
     * remain eligible for an explicit staff invitation from an Owner or Admin.
     *
     * @throws ValidationException
     */
    protected function ensureTargetUserEligibleForStaffInvite(
        string $schoolId,
        ?User $existingUser,
        ?Membership $lockedExistingMembership,
        string $errorKey = 'email',
    ): void {
        if (! $existingUser instanceof User || ! $lockedExistingMembership instanceof Membership) {
            return;
        }

        $staffProfile = StaffProfile::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('membership_id', $lockedExistingMembership->id)
            ->lockForUpdate()
            ->first();

        if (! $staffProfile instanceof StaffProfile) {
            $existingUser->unsetRelation('roles')->unsetRelation('permissions');

            if ($existingUser->staffRoleForSchool($schoolId) !== null) {
                throw ValidationException::withMessages([
                    $errorKey => __('Already on your staff.'),
                ]);
            }

            return;
        }

        if ($staffProfile->isActive()) {
            throw ValidationException::withMessages([
                $errorKey => __('Already on your staff.'),
            ]);
        }

        throw ValidationException::withMessages([
            $errorKey => __('This person was disabled. Re-enable them instead.'),
        ]);
    }

    /**
     * Lock remaining active Owner staff profiles joined to active memberships and verify at least one stays active.
     *
     * @throws ValidationException
     */
    protected function ensureOtherActiveOwnerRemains(School $school, Membership $lockedMembership): void
    {
        $anotherActiveOwnerExists = Membership::query()
            ->join('staff_profiles', 'staff_profiles.membership_id', '=', 'memberships.id')
            ->where('memberships.school_id', $school->id)
            ->where('memberships.status', MembershipStatus::Active)
            ->where('memberships.id', '!=', $lockedMembership->id)
            ->where('staff_profiles.school_id', $school->id)
            ->where('staff_profiles.status', MembershipStatus::Active)
            ->withSchoolRole(SchoolRole::Owner, $school->id)
            ->lockForUpdate()
            ->exists();

        if (! $anotherActiveOwnerExists) {
            throw ValidationException::withMessages([
                'membership' => __('A school must always have at least one active Owner.'),
            ]);
        }
    }
}
