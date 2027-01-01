<?php

namespace App\Livewire\Staff\Show;

use App\Enums\SchoolRole;
use App\Enums\StaffTab;
use App\Livewire\Staff\StaffFormModal;
use App\Models\Membership;
use App\Models\School;
use App\Queries\StaffDirectoryQuery;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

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
 * @property-read list<StaffTab> $tabs
 */
#[Title('Staff details')]
#[On(StaffFormModal::STAFF_CHANGED_EVENT)]
class Index extends Component
{
    /**
     * ULID of the viewed staff membership, set on mount and re-authorized on every request.
     */
    #[Locked]
    public string $membershipId = '';

    /**
     * Active tab slug kept in sync with the URL query string.
     *
     * Requires `history: false` while `#[Locked]` is present: `#[Url]` applies `?tab=` server-side during mount(),
     * whereas `history: true` pushes history entries that replay client updates against the locked property on Back/Forward.
     */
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
     * Switch the active detail tab, falling back to Overview for unknown or tampered input.
     *
     * Selecting the tab that is already open skips re-rendering the shell and its Overview panel. boot() still
     * loads the staff member to re-check view access, as on every request.
     */
    public function setTab(mixed $tab): void
    {
        $resolvedTab = StaffTab::resolve($tab)->value;

        if ($resolvedTab === $this->activeTab) {
            $this->skipRender();

            return;
        }

        $this->activeTab = $resolvedTab;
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
     * Determine whether the authenticated user may open the edit modal for this membership, including their own record.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('updateEmploymentDetails', $this->membership) ?? false;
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
     * Get every tab of the staff profile, in navigation order. Only Overview is built; the rest show a coming-soon panel.
     *
     * @return list<StaffTab>
     */
    #[Computed]
    public function tabs(): array
    {
        return StaffTab::cases();
    }

    /**
     * Render the staff details shell view.
     */
    public function render(): View
    {
        return view('livewire.staff.show.index');
    }
}
