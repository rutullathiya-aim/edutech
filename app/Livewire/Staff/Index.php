<?php

namespace App\Livewire\Staff;

use App\Enums\SchoolRole;
use App\Enums\StaffStatusFilter;
use App\Livewire\Concerns\InteractsWithTableSearch;
use App\Models\AcademicYear;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Queries\StaffDirectoryQuery;
use App\Support\TablePageSize;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Staff directory: searchable, filterable, sortable list of staff members and open invitations, with summary stats.
 *
 * Re-reads its rows when the embedded staff or invitation modal reports a change.
 *
 * @phpstan-import-type StaffRow from StaffDirectoryQuery
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canCreate
 * @property-read bool $canManageStaff
 * @property-read bool $canManageInvitations
 * @property-read list<array{value: string, label: string}> $filterStatusOptions
 * @property-read list<array{value: string, label: string}> $filterRoleOptions
 * @property-read array{column: string, direction: 'asc'|'desc'} $sortState
 * @property-read LengthAwarePaginator<int, StaffRow> $staffs
 * @property-read bool $hasActiveFilters
 * @property-read array{total_count: int, active_count: int, disabled_count: int, pending_invitations: int} $stats
 * @property-read array<string, array{resend: bool, revoke: bool, update: bool}> $rowActions
 * @property-read bool $canActOnRows
 */
#[Title('Staff')]
class Index extends Component
{
    use InteractsWithTableSearch;
    use WithPagination;

    private const int PER_PAGE = 25;

    /** Key the user's rows-per-page choice for this table is saved under. */
    private const string PAGE_SIZE_KEY = 'staff';

    #[Url(except: '')]
    public mixed $search = '';

    #[Url(as: 'role', except: '')]
    public mixed $roleFilter = '';

    #[Url(as: 'status', except: '')]
    public mixed $statusFilter = '';

    #[Url(except: StaffDirectoryQuery::SORT_JOINED)]
    public mixed $sortBy = StaffDirectoryQuery::SORT_JOINED;

    #[Url(except: 'asc')]
    public mixed $sortDirection = 'asc';

    /** Rows shown per page, one of TablePageSize::OPTIONS. */
    #[Url(except: self::PER_PAGE)]
    public mixed $perPage = self::PER_PAGE;

    /** Tracks null lookups because Livewire's BaseComputed uses ??= and would otherwise re-query null within a request. */
    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Re-authorize staff directory access on every Livewire request.
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Membership::class);
    }

    /**
     * Normalize URL-hydrated filter, sort, and page query parameters on initial mount.
     */
    public function mount(): void
    {
        $this->search = $this->clampSearch($this->search);
        $role = $this->normalizedRoleFilter();
        $this->roleFilter = $role instanceof SchoolRole ? $role->value : '';
        $status = $this->normalizedStatusFilter();
        $this->statusFilter = $status instanceof StaffStatusFilter ? $status->value : '';
        $this->sortBy = $this->normalizedSortBy();
        $this->sortDirection = $this->normalizedSortDirection();
        $this->perPage = TablePageSize::initial($this->perPage, self::PAGE_SIZE_KEY, self::PER_PAGE);
        $this->showLastPageWhenCurrentPageIsEmpty();
    }

    /**
     * Clamp the search term, go back to the first page, and re-read the rows.
     */
    public function updatedSearch(): void
    {
        $this->search = $this->clampSearch($this->search);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Keep only a valid staff role filter, go back to the first page, and re-read the rows.
     */
    public function updatedRoleFilter(): void
    {
        $role = $this->normalizedRoleFilter();
        $this->roleFilter = $role instanceof SchoolRole ? $role->value : '';
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Keep only a valid status filter, go back to the first page, and re-read the rows.
     */
    public function updatedStatusFilter(): void
    {
        $status = $this->normalizedStatusFilter();
        $this->statusFilter = $status instanceof StaffStatusFilter ? $status->value : '';
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Keep only a sortable column, go back to the first page, and re-read the rows.
     */
    public function updatedSortBy(): void
    {
        $this->sortBy = $this->normalizedSortBy();
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Keep only asc or desc, go back to the first page, and re-read the rows.
     */
    public function updatedSortDirection(): void
    {
        $this->sortDirection = $this->normalizedSortDirection();
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Keep only an offered page size, go back to the first page, and re-read the rows.
     */
    public function updatedPerPage(): void
    {
        $this->perPage = TablePageSize::choose($this->perPage, self::PAGE_SIZE_KEY, self::PER_PAGE);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Toggle sorting direction for the active column, or switch to the requested sortable column ascending.
     */
    public function sort(mixed $column): void
    {
        if (! is_string($column) || ! in_array($column, StaffDirectoryQuery::SORTABLE_COLUMNS, true)) {
            return;
        }

        $current = $this->sortState;

        if ($current['column'] === $column) {
            $this->sortBy = $column;
            $this->sortDirection = $current['direction'] === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Return the validated, normalized sort column and direction for querying and rendering.
     *
     * @return array{column: string, direction: 'asc'|'desc'}
     */
    #[Computed]
    public function sortState(): array
    {
        return [
            'column' => $this->normalizedSortBy(),
            'direction' => $this->normalizedSortDirection(),
        ];
    }

    /**
     * Clear the search, role, and status filters and show the first page.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'roleFilter', 'statusFilter']);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Get the staff roles offered in the role filter.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterRoleOptions(): array
    {
        return SchoolRole::staffOptions();
    }

    /**
     * Get the status options offered in the status filter.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterStatusOptions(): array
    {
        return StaffStatusFilter::options();
    }

    /**
     * Determine whether a search, role, or status filter is narrowing the list.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== ''
            || $this->normalizedRoleFilter() instanceof SchoolRole
            || $this->normalizedStatusFilter() instanceof StaffStatusFilter;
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
     * Load the current academic year for the header, caching null lookups within the request.
     */
    #[Computed]
    public function currentAcademicYear(): ?AcademicYear
    {
        if (! $this->currentAcademicYearLoaded) {
            $this->resolvedCurrentAcademicYear = AcademicYear::query()
                ->current()
                ->first(['id', 'name']);
            $this->currentAcademicYearLoaded = true;
        }

        return $this->resolvedCurrentAcademicYear;
    }

    /**
     * Load SQL-paginated staff memberships and open invitations for the current page.
     *
     * @return LengthAwarePaginator<int, StaffRow>
     */
    #[Computed]
    public function staffs(): LengthAwarePaginator
    {
        $sort = $this->sortState;

        return app(StaffDirectoryQuery::class)->paginate(
            schoolId: $this->school->id,
            search: $this->normalizedSearch(),
            roleFilter: $this->normalizedRoleFilter(),
            statusFilter: $this->normalizedStatusFilter(),
            page: (int) $this->getPage(),
            perPage: TablePageSize::normalize($this->perPage, self::PER_PAGE),
            sortBy: $sort['column'],
            sortDirection: $sort['direction'],
        );
    }

    /**
     * Compute staff directory summary metrics via lightweight SQL aggregates.
     *
     * @return array{total_count: int, active_count: int, disabled_count: int, pending_invitations: int}
     */
    #[Computed]
    public function stats(): array
    {
        return app(StaffDirectoryQuery::class)->stats($this->school->id);
    }

    /**
     * Determine whether the authenticated user may invite new staff members.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Invitation::class) ?? false;
    }

    /**
     * Determine whether the authenticated user may edit staff members, which embeds the edit modal.
     */
    #[Computed]
    public function canManageStaff(): bool
    {
        return auth()->user()?->can('manageAny', Membership::class) ?? false;
    }

    /**
     * Determine whether the authenticated user may resend or revoke invitations, which embeds their confirmation.
     */
    #[Computed]
    public function canManageInvitations(): bool
    {
        return auth()->user()?->can('manageAny', Invitation::class) ?? false;
    }

    /**
     * Compute per-row action permissions for the current page of staff and invitation rows.
     *
     * Skips the per-row policy checks for users who can neither manage staff nor manage invitations.
     *
     * @return array<string, array{resend: bool, revoke: bool, update: bool}>
     */
    #[Computed]
    public function rowActions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $canManageStaff = $this->canManageStaff;
        $canManageInvitations = $this->canManageInvitations;

        if (! $canManageStaff && ! $canManageInvitations) {
            return [];
        }

        $actions = [];

        foreach ($this->staffs as $row) {
            $invitation = $row['invitation'];
            $membership = $row['membership'];

            $actions[$row['key']] = [
                'resend' => $canManageInvitations && $invitation instanceof Invitation && $user->can('resend', $invitation),
                'revoke' => $canManageInvitations && $invitation instanceof Invitation && $user->can('revoke', $invitation),
                'update' => $canManageStaff && $membership instanceof Membership && $user->can('updateEmploymentDetails', $membership),
            ];
        }

        return $actions;
    }

    /**
     * Determine whether any row on the current page exposes an actionable control.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        foreach ($this->rowActions as $flags) {
            if ($flags['resend'] || $flags['revoke'] || $flags['update']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Re-read the directory after the staff or invitation modal changed a record, or found it changed elsewhere.
     */
    #[On(StaffFormModal::STAFF_CHANGED_EVENT)]
    public function refreshDirectory(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Render the staff directory view.
     */
    public function render(): View
    {
        return view('livewire.staff.index');
    }

    /**
     * Invalidate filter-dependent computed caches when search or filter state changes.
     */
    private function clearFilterCaches(): void
    {
        unset(
            $this->staffs,
            $this->hasActiveFilters,
            $this->sortState,
            $this->rowActions,
            $this->canActOnRows,
        );
    }

    /**
     * Clear all component computed property caches after a mutation, stepping back a page if the mutation emptied it.
     */
    private function clearComputedCaches(): void
    {
        $this->clearFilterCaches();

        unset(
            $this->stats,
            $this->canCreate,
            $this->canManageStaff,
            $this->canManageInvitations,
        );

        $this->showLastPageWhenCurrentPageIsEmpty();
    }

    /**
     * Move to the last page when the current page has no rows, e.g. after its only row was revoked or filtered out.
     */
    private function showLastPageWhenCurrentPageIsEmpty(): void
    {
        $staffs = $this->staffs;

        if ($staffs->isEmpty() && $staffs->currentPage() > 1) {
            $this->setPage($staffs->lastPage());
            $this->clearFilterCaches();
        }
    }

    /**
     * Get the selected staff role filter, or null when none or an invalid value is set.
     */
    private function normalizedRoleFilter(): ?SchoolRole
    {
        if (! is_string($this->roleFilter)) {
            return null;
        }

        $role = SchoolRole::tryFrom(trim($this->roleFilter));

        return $role instanceof SchoolRole && $role->isStaff() ? $role : null;
    }

    /**
     * Get the selected status filter, or null when none or an invalid value is set.
     */
    private function normalizedStatusFilter(): ?StaffStatusFilter
    {
        return is_string($this->statusFilter) ? StaffStatusFilter::tryFrom(trim($this->statusFilter)) : null;
    }

    /**
     * Get the selected sort column, falling back to the joining date for invalid values.
     */
    private function normalizedSortBy(): string
    {
        if (is_string($this->sortBy) && in_array($this->sortBy, StaffDirectoryQuery::SORTABLE_COLUMNS, true)) {
            return $this->sortBy;
        }

        return StaffDirectoryQuery::SORT_JOINED;
    }

    /**
     * Get the selected sort direction, falling back to ascending for invalid values.
     *
     * @return 'asc'|'desc'
     */
    private function normalizedSortDirection(): string
    {
        return $this->sortDirection === 'desc' ? 'desc' : 'asc';
    }
}
