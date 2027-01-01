<?php

namespace App\Livewire\Staff\Show;

use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Livewire\Staff\StaffFormModal;
use App\Models\Membership;
use App\Models\School;
use App\Queries\StaffDirectoryQuery;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Overview tab of a staff profile: personal, employment, contact and access details.
 *
 * Re-renders with freshly loaded data when the staff modal reports a change.
 *
 * @property-read School $school
 * @property-read Membership $membership
 * @property-read SchoolRole|null $staffRole
 * @property-read bool $isDualRoleParent
 * @property-read int|null $ageYears
 * @property-read list<string> $permissionModules
 */
#[On(StaffFormModal::STAFF_CHANGED_EVENT)]
class Overview extends Component
{
    #[Locked]
    public string $membershipId = '';

    private ?Membership $resolvedMembership = null;

    /**
     * Re-authorize staff viewing access on every Livewire request once bound (403 before 404).
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Membership::class);

        if ($this->membershipId !== '') {
            if (! Str::isUlid($this->membershipId)) {
                abort(404);
            }

            $this->authorize('view', $this->membership);
        }
    }

    /**
     * Mount the overview tab, reusing the parent's loaded membership to avoid duplicate queries on first paint.
     */
    public function mount(Membership $membership): void
    {
        if ($membership->school_id !== $this->school->id) {
            abort(404);
        }

        $this->authorize('view', $membership);

        $this->membershipId = $membership->id;
        $this->resolvedMembership = $membership;
        unset($this->membership);
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Load the staff membership with the user attributes the overview shows, for the current school.
     */
    #[Computed]
    public function membership(): Membership
    {
        if ($this->resolvedMembership instanceof Membership && $this->resolvedMembership->id === $this->membershipId) {
            return $this->resolvedMembership;
        }

        return $this->resolvedMembership = app(StaffDirectoryQuery::class)->findStaffMembershipOrFail(
            schoolId: $this->school->id,
            membershipId: $this->membershipId,
            userColumns: StaffDirectoryQuery::OVERVIEW_USER_COLUMNS,
        );
    }

    /**
     * Resolve the staff member's highest-ranking role in the current school.
     */
    #[Computed]
    public function staffRole(): ?SchoolRole
    {
        return $this->membership->staffRole();
    }

    /**
     * Determine whether the viewed membership also holds the Parent role in the current school.
     */
    #[Computed]
    public function isDualRoleParent(): bool
    {
        return $this->membership->holdsParentRole();
    }

    /**
     * Compute the staff member's age in whole years for non-future dates of birth.
     */
    #[Computed]
    public function ageYears(): ?int
    {
        $dateOfBirth = $this->membership->user->date_of_birth;

        if ($dateOfBirth === null || $dateOfBirth->isFuture()) {
            return null;
        }

        return (int) $dateOfBirth->diffInYears(IndianDate::today());
    }

    /**
     * Resolve the access modules the viewed staff member's roles grant in this school, in permission order.
     *
     * Runs no queries: the member's roles for this school are eager-loaded with the membership, and each
     * permission's roles come from Spatie's permission cache, matched by role key as Spatie's own role check
     * does. Only role grants count because this application never assigns permissions directly to users.
     *
     * @return list<string>
     */
    #[Computed]
    public function permissionModules(): array
    {
        $membership = $this->membership;

        if (! $membership->isEffectivelyActiveStaff()) {
            return [];
        }

        $roleKeys = $membership->user->roles->modelKeys();

        if ($roleKeys === []) {
            return [];
        }

        $guardName = (string) config('auth.defaults.guard', 'web');
        $grantedPermissionNames = [];

        foreach (app(PermissionRegistrar::class)->getPermissions(['guard_name' => $guardName]) as $permission) {
            if ($permission instanceof Permission && $permission->roles->contains(static fn (Role $role): bool => in_array($role->getKey(), $roleKeys, true))) {
                $grantedPermissionNames[] = $permission->name;
            }
        }

        $modules = [];

        foreach (SchoolPermission::cases() as $schoolPermission) {
            if (in_array($schoolPermission->value, $grantedPermissionNames, true)) {
                $modules[] = $schoolPermission->moduleLabel();
            }
        }

        return array_values(array_unique($modules));
    }

    /**
     * Render the overview tab view.
     */
    public function render(): View
    {
        return view('livewire.staff.show.overview');
    }
}
