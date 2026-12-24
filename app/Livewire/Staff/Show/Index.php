<?php

namespace App\Livewire\Staff\Show;

use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Enums\StaffTab;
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
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Tabbed shell and summary header for viewing and managing an individual staff membership.
 *
 * Re-renders with freshly loaded data when the embedded staff modal reports a change.
 *
 * @property-read School $school
 * @property-read Membership $membership
 * @property-read SchoolRole|null $staffRole
 * @property-read bool $canManage
 * @property-read bool $isDualRoleParent
 * @property-read list<string> $permissionModules
 * @property-read int|null $ageYears
 * @property-read list<StaffTab> $tabs
 */
#[Title('Staff details')]
#[On(StaffFormModal::STAFF_CHANGED_EVENT)]
class Index extends Component
{
    #[Locked]
    public string $membershipId = '';

    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = StaffTab::Overview->value;

    /**
     * Re-authorize staff viewing access on every Livewire request (403 before 404).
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
     * Mount the component for the requested staff membership, aborting 404 for cross-school or non-staff IDs.
     *
     * Accepts a Membership|string union so Livewire skips implicit route-model binding; this lets
     * us enforce viewAny (403) before tenant-scoped lookup (404) for anti-enumeration ordering.
     */
    public function mount(Membership|string $membership): void
    {
        $membershipId = $membership instanceof Membership ? $membership->id : trim($membership);

        if (! Str::isUlid($membershipId)) {
            abort(404);
        }

        $this->membershipId = $membershipId;

        // boot() already enforces viewAny (403) first so unauthorized actors never learn whether an ID exists;
        // resolve the scoped staff membership (404 for cross-school or non-staff IDs) before checking view.
        $resolvedMembership = $this->membership;
        $this->authorize('view', $resolvedMembership);

        // #[Url] has already copied ?tab= into activeTab (keeping the default for non-string values).
        $this->activeTab = StaffTab::resolve($this->activeTab)->value;
    }

    /**
     * Switch the active detail tab.
     */
    public function setTab(mixed $tab): void
    {
        $this->activeTab = StaffTab::resolve($tab)->value;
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
     * Load the staff membership and summary user attributes for the current school.
     */
    #[Computed]
    public function membership(): Membership
    {
        return app(StaffDirectoryQuery::class)->findStaffMembershipOrFail(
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
     * Determine whether the authenticated user may edit or toggle this staff membership.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('update', $this->membership) ?? false;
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
     * Get the built tabs for the staff detail view, in navigation order.
     *
     * @return list<StaffTab>
     */
    #[Computed]
    public function tabs(): array
    {
        return StaffTab::available();
    }

    /**
     * Render the staff details shell view.
     */
    public function render(): View
    {
        return view('livewire.staff.show.index');
    }
}
