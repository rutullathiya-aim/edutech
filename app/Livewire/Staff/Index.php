<?php

namespace App\Livewire\Staff;

use App\Actions\Staff\ResendInvitation;
use App\Actions\Staff\RevokeInvitation;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Staff\Concerns\InteractsWithStaffModal;
use App\Models\AcademicYear;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Queries\StaffDirectoryQuery;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @phpstan-import-type StaffRow from StaffDirectoryQuery
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canManage
 * @property-read list<SchoolRole> $assignableRoles
 * @property-read list<array{value: string, label: string}> $filterStatusOptions
 * @property-read list<SchoolRole> $filterRoleOptions
 * @property-read LengthAwarePaginator<int, StaffRow> $staffs
 * @property-read bool $hasSearchFilter
 * @property-read bool $hasActiveFilters
 * @property-read array{total_count: int, active_count: int, disabled_count: int, pending_invitations: int} $stats
 * @property-read bool $canActOnRows
 * @property-read list<MembershipStatus> $statusOptions
 * @property-read bool $isDisablingSelected
 */
#[Title('Staff')]
class Index extends Component
{
    use InteractsWithStaffModal, WithPagination;

    private const int PER_PAGE = 25;

    private const int MAX_SEARCH_LENGTH = 100;

    private const string PENDING_STATUS_FILTER = 'pending';

    public mixed $search = '';

    public mixed $roleFilter = '';

    public mixed $statusFilter = '';

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Re-authorize staff directory access on every Livewire request.
     */
    public function boot(): void
    {
        if ($schoolId = CurrentSchool::id()) {
            setPermissionsTeamId($schoolId);
        }

        $this->authorize('viewAny', Membership::class);
    }

    /**
     * Normalize non-string search payloads, bound length, and reset pagination whenever search changes.
     */
    public function updatedSearch(): void
    {
        $this->search = $this->clampSearch($this->search);
        $this->resetPage();

        $this->clearFilterCaches();
    }

    /**
     * Normalize non-string or non-staff role payloads and reset pagination whenever role filter changes.
     */
    public function updatedRoleFilter(): void
    {
        $this->roleFilter = $this->normalizedRoleFilter()?->value ?? '';
        $this->resetPage();

        $this->clearFilterCaches();
    }

    /**
     * Normalize non-string status payloads and reset pagination whenever status filter changes.
     */
    public function updatedStatusFilter(): void
    {
        if (! is_string($this->statusFilter)) {
            $this->statusFilter = '';
        } else {
            $trimmed = trim($this->statusFilter);
            $matchedStatus = MembershipStatus::tryFrom($trimmed);

            $this->statusFilter = match (true) {
                $trimmed === self::PENDING_STATUS_FILTER => self::PENDING_STATUS_FILTER,
                $matchedStatus instanceof MembershipStatus => $matchedStatus->value,
                default => '',
            };
        }

        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Clear search, role, and status filters for the staff table.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'roleFilter', 'statusFilter']);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Resend an open invitation with token rotation and cooldown enforcement.
     */
    public function resendInvitation(mixed $invitationId, ResendInvitation $resendInvitation): void
    {
        $invitation = $this->findSchoolInvitationOrFail($invitationId);
        $this->authorize('resend', $invitation);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $resendInvitation->handle($actor, $invitation);
        } catch (ValidationException $e) {
            $message = $e->validator->errors()->first();
            Flux::toast(variant: 'danger', text: $message !== '' ? $message : __('Unable to resend invitation.'));

            throw $e;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Invitation resent.'));
    }

    /**
     * Revoke an open invitation in the current school.
     */
    public function revokeInvitation(mixed $invitationId, RevokeInvitation $revokeInvitation): void
    {
        $invitation = $this->findSchoolInvitationOrFail($invitationId);
        $this->authorize('revoke', $invitation);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $revokeInvitation->handle($actor, $invitation);

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Invitation revoked.'));
    }

    /**
     * Get the current school from tenant context.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get the current school's active academic year, if one is marked current.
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
     * Determine whether the current user can create staff memberships in the current school.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Membership::class) ?? false;
    }

    /**
     * Get the roles the current actor can invite or assign.
     *
     * @return list<SchoolRole>
     */
    #[Computed]
    public function assignableRoles(): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return [];
        }

        $actorStaffRole = $actor->staffRoleForSchool($this->school->id);

        return $actorStaffRole !== null ? SchoolRole::assignableBy($actorStaffRole) : [];
    }

    /**
     * Get the staff role options exposed in the directory filter dropdown.
     *
     * @return list<SchoolRole>
     */
    #[Computed]
    public function filterRoleOptions(): array
    {
        return SchoolRole::staffCases();
    }

    /**
     * Get the status options exposed in the directory filter dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterStatusOptions(): array
    {
        $options = array_map(
            static fn (MembershipStatus $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
            ],
            MembershipStatus::cases(),
        );

        $options[] = [
            'value' => self::PENDING_STATUS_FILTER,
            'label' => Lang::string('Pending'),
        ];

        return $options;
    }

    /**
     * Build SQL-paginated unified staff rows for the current page.
     *
     * @return LengthAwarePaginator<int, StaffRow>
     */
    #[Computed]
    public function staffs(): LengthAwarePaginator
    {
        return app(StaffDirectoryQuery::class)->paginate(
            schoolId: $this->school->id,
            search: $this->normalizedSearch(),
            roleFilter: $this->normalizedRoleFilter(),
            statusFilter: $this->normalizedStatusFilter(),
            pendingOnly: $this->isPendingStatusFilter(),
            page: (int) $this->getPage(),
            perPage: self::PER_PAGE,
            onPageClamped: fn (int $clampedPage): mixed => $this->setPage($clampedPage),
        );
    }

    /**
     * Determine whether a search term is currently entered.
     */
    #[Computed]
    public function hasSearchFilter(): bool
    {
        return $this->normalizedSearch() !== '';
    }

    /**
     * Determine whether any table search, role, or status filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->hasSearchFilter
            || $this->normalizedRoleFilter() instanceof SchoolRole
            || $this->normalizedStatusFilter() instanceof MembershipStatus
            || $this->isPendingStatusFilter();
    }

    /**
     * Compute summary statistics for the current school's staff via lightweight SQL aggregates.
     *
     * @return array{total_count: int, active_count: int, disabled_count: int, pending_invitations: int}
     */
    #[Computed]
    public function stats(): array
    {
        return app(StaffDirectoryQuery::class)->stats($this->school->id);
    }

    /**
     * Determine whether the current user can create or update memberships in the current school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate || $this->canUpdateVisibleMemberships();
    }

    /**
     * Determine whether any row on the current page exposes an action control.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($this->staffs as $row) {
            $invitation = $row['invitation'];
            if ($invitation instanceof Invitation && ($user->can('resend', $invitation) || $user->can('revoke', $invitation))) {
                return true;
            }

            $membership = $row['membership'];
            if ($membership instanceof Membership && $membership->user_id !== $user->id && $user->can('update', $membership)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Render the staff directory component view.
     */
    public function render(): View
    {
        return view('livewire.staff.index');
    }

    /**
     * Invalidate only table-filter computed caches when search or filter state changes.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->staffs,
            $this->hasSearchFilter,
            $this->hasActiveFilters,
            $this->canActOnRows,
            $this->canManage,
        );
    }

    /**
     * Invalidate all request-cached computed properties before re-rendering.
     */
    protected function clearComputedCaches(): void
    {
        $this->clearFilterCaches();
        $this->clearModalComputedCaches();

        unset(
            $this->stats,
            $this->canCreate,
            $this->canManage,
            $this->assignableRoles,
        );
    }

    /**
     * Check update permission only across memberships rendered on the current page.
     */
    private function canUpdateVisibleMemberships(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($this->staffs as $row) {
            $membership = $row['membership'];

            if ($membership instanceof Membership && $membership->user_id !== $user->id && $user->can('update', $membership)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bound client-supplied search input cleanly to a safe maximum length.
     */
    private function clampSearch(mixed $value): string
    {
        return is_string($value) ? mb_substr($value, 0, self::MAX_SEARCH_LENGTH) : '';
    }

    /**
     * Normalize any client-supplied search value safely to a bounded lowercase trimmed string.
     */
    private function normalizedSearch(): string
    {
        return mb_strtolower(trim($this->clampSearch($this->search)));
    }

    /**
     * Normalize any client-supplied role filter safely to a valid staff SchoolRole enum case.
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
     * Normalize any client-supplied status filter safely to a valid MembershipStatus enum case.
     */
    private function normalizedStatusFilter(): ?MembershipStatus
    {
        return is_string($this->statusFilter) ? MembershipStatus::tryFrom(trim($this->statusFilter)) : null;
    }

    /**
     * Determine whether the view is currently filtered exclusively to pending invitations.
     */
    private function isPendingStatusFilter(): bool
    {
        return is_string($this->statusFilter) && trim($this->statusFilter) === self::PENDING_STATUS_FILTER;
    }

    /**
     * Resolve an invitation strictly scoped to the current school or abort cleanly if tampered input is not a valid ULID.
     *
     * @throws ModelNotFoundException<Invitation>
     */
    private function findSchoolInvitationOrFail(mixed $invitationId, bool $onlyOpen = false): Invitation
    {
        $trimmedId = is_string($invitationId) ? trim($invitationId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $query = Invitation::query()->where('school_id', $this->school->id);

        if ($onlyOpen) {
            $query->open();
        }

        return $query->findOrFail($trimmedId);
    }
}
