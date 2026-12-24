<?php

namespace App\Livewire\Staff;

use App\Actions\Staff\ResendInvitation;
use App\Actions\Staff\RevokeInvitation;
use App\Enums\SchoolRole;
use App\Enums\StaffStatusFilter;
use App\Models\AcademicYear;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Queries\StaffDirectoryQuery;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @phpstan-import-type StaffRow from StaffDirectoryQuery
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canCreate
 * @property-read list<array{value: string, label: string}> $filterStatusOptions
 * @property-read list<SchoolRole> $filterRoleOptions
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
    use WithPagination;

    private const int PER_PAGE = 25;

    private const int MAX_SEARCH_LENGTH = 100;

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
        $this->showLastPageWhenCurrentPageIsEmpty();
    }

    public function updatedSearch(): void
    {
        $this->search = $this->clampSearch($this->search);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    public function updatedRoleFilter(): void
    {
        $role = $this->normalizedRoleFilter();
        $this->roleFilter = $role instanceof SchoolRole ? $role->value : '';
        $this->resetPage();
        $this->clearFilterCaches();
    }

    public function updatedStatusFilter(): void
    {
        $status = $this->normalizedStatusFilter();
        $this->statusFilter = $status instanceof StaffStatusFilter ? $status->value : '';
        $this->resetPage();
        $this->clearFilterCaches();
    }

    public function updatedSortBy(): void
    {
        $this->sortBy = $this->normalizedSortBy();
        $this->resetPage();
        $this->clearFilterCaches();
    }

    public function updatedSortDirection(): void
    {
        $this->sortDirection = $this->normalizedSortDirection();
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

    public function resetFilters(): void
    {
        $this->reset(['search', 'roleFilter', 'statusFilter']);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * @return list<SchoolRole>
     */
    #[Computed]
    public function filterRoleOptions(): array
    {
        return SchoolRole::staffCases();
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterStatusOptions(): array
    {
        return StaffStatusFilter::options();
    }

    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== ''
            || $this->normalizedRoleFilter() instanceof SchoolRole
            || $this->normalizedStatusFilter() instanceof StaffStatusFilter;
    }

    /**
     * Resend an open staff invitation (deliberately aborts 404 for cross-school or non-staff IDs).
     */
    public function resendInvitation(mixed $invitationId, ResendInvitation $resendInvitation): void
    {
        $authorized = $this->authorizeInvitationAction($invitationId, 'resend');

        if ($authorized === null) {
            $this->handleUnavailableInvitation();

            return;
        }

        [$invitation, $actor] = $authorized;

        try {
            $resendInvitation->handle($actor, $invitation);
        } catch (ValidationException $e) {
            $message = $e->validator->errors()->first();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: $message !== '' ? $message : __('Unable to resend invitation.'));

            return;
        } catch (ModelNotFoundException) {
            $this->handleUnavailableInvitation();

            return;
        } catch (AuthorizationException $e) {
            $this->rethrowUnlessStaleInvitation($actor, $invitation, $e);

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Invitation resent.'));
    }

    /**
     * Revoke an open staff invitation (deliberately aborts 404 for cross-school or non-staff IDs).
     */
    public function revokeInvitation(mixed $invitationId, RevokeInvitation $revokeInvitation): void
    {
        $authorized = $this->authorizeInvitationAction($invitationId, 'revoke');

        if ($authorized === null) {
            $this->handleUnavailableInvitation();

            return;
        }

        [$invitation, $actor] = $authorized;

        try {
            $revokeInvitation->handle($actor, $invitation);
        } catch (ModelNotFoundException) {
            $this->handleUnavailableInvitation();

            return;
        } catch (AuthorizationException $e) {
            $this->rethrowUnlessStaleInvitation($actor, $invitation, $e);

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Invitation revoked.'));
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
            perPage: self::PER_PAGE,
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
     * Compute per-row action permissions for the current page of staff and invitation rows.
     *
     * @return array<string, array{resend: bool, revoke: bool, update: bool}>
     */
    #[Computed]
    public function rowActions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $this->canCreate) {
            return [];
        }

        $actions = [];

        foreach ($this->staffs as $row) {
            $invitation = $row['invitation'];
            $membership = $row['membership'];

            $actions[$row['key']] = [
                'resend' => $invitation instanceof Invitation && $user->can('resend', $invitation),
                'revoke' => $invitation instanceof Invitation && $user->can('revoke', $invitation),
                'update' => $membership instanceof Membership && $user->can('update', $membership),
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
     * Re-read the directory after the staff modal saved, or found the edited record changed elsewhere.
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
     * Resolve and authorize a staff invitation, returning null when an authorized actor targets an already-closed invitation.
     *
     * @return array{0: Invitation, 1: User}|null
     *
     * @throws ModelNotFoundException<Invitation>
     * @throws AuthorizationException
     */
    private function authorizeInvitationAction(mixed $invitationId, string $ability): ?array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        // Enforce StaffManage (403) before validating the ID format or running the scoped lookup (404).
        $this->authorize('manageAny', Invitation::class);

        $trimmedId = is_string($invitationId) ? trim($invitationId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $invitation = app(StaffDirectoryQuery::class)->findInvitationOrFail($this->school->id, $trimmedId);

        if ($this->isStaleAuthorizedInvitation($actor, $invitation)) {
            return null;
        }

        $this->authorize($ability, $invitation);

        return [$invitation, $actor];
    }

    private function clampSearch(mixed $value): string
    {
        return is_string($value) ? mb_substr($value, 0, self::MAX_SEARCH_LENGTH) : '';
    }

    private function normalizedSearch(): string
    {
        return mb_strtolower(trim($this->clampSearch($this->search)));
    }

    private function normalizedRoleFilter(): ?SchoolRole
    {
        if (! is_string($this->roleFilter)) {
            return null;
        }

        $role = SchoolRole::tryFrom(trim($this->roleFilter));

        return $role instanceof SchoolRole && $role->isStaff() ? $role : null;
    }

    private function normalizedStatusFilter(): ?StaffStatusFilter
    {
        return is_string($this->statusFilter) ? StaffStatusFilter::tryFrom(trim($this->statusFilter)) : null;
    }

    private function normalizedSortBy(): string
    {
        if (is_string($this->sortBy) && in_array($this->sortBy, StaffDirectoryQuery::SORTABLE_COLUMNS, true)) {
            return $this->sortBy;
        }

        return StaffDirectoryQuery::SORT_JOINED;
    }

    /**
     * @return 'asc'|'desc'
     */
    private function normalizedSortDirection(): string
    {
        return $this->sortDirection === 'desc' ? 'desc' : 'asc';
    }

    /**
     * Determine whether an actor authorized to manage the invitation's role hit an already-accepted or revoked invitation.
     */
    private function isStaleAuthorizedInvitation(User $actor, Invitation $invitation): bool
    {
        if (! $invitation->isAccepted() && ! $invitation->isRevoked()) {
            return false;
        }

        $actorRole = $actor->staffRoleForSchool($this->school->id);

        return $actor->can('manageAny', Invitation::class)
            && $actorRole !== null
            && $actorRole->canManage($invitation->role);
    }

    /**
     * Convert a concurrent-race AuthorizationException into a toast when the invitation closed mid-request.
     *
     * @throws AuthorizationException
     */
    private function rethrowUnlessStaleInvitation(User $actor, Invitation $invitation, AuthorizationException $exception): void
    {
        $freshInvitation = $invitation->fresh();

        if (! $freshInvitation instanceof Invitation || $this->isStaleAuthorizedInvitation($actor, $freshInvitation)) {
            $this->handleUnavailableInvitation();

            return;
        }

        throw $exception;
    }

    /**
     * Refresh directory state and notify the user when an invitation is no longer open or was deleted.
     */
    private function handleUnavailableInvitation(): void
    {
        $this->clearComputedCaches();
        Flux::toast(variant: 'danger', text: __('This invitation is no longer available.'));
    }
}
