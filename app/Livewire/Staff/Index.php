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
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @phpstan-type StaffRow array{
 *     key: string,
 *     row_test: string,
 *     name: string,
 *     email: string|null,
 *     mobile: string|null,
 *     role: SchoolRole|null,
 *     joined_label: string,
 *     membership: Membership|null,
 *     invitation: Invitation|null,
 * }
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canManage
 * @property-read list<SchoolRole> $assignableRoles
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, Invitation> $openInvitations
 * @property-read int $pendingInvitationCount
 * @property-read Collection<int, Membership> $filteredMemberships
 * @property-read Collection<int, Invitation> $filteredInvitations
 * @property-read list<array{value: string, label: string}> $filterStatusOptions
 * @property-read list<StaffRow> $staffs
 * @property-read Invitation|null $viewingInvitation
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
    use InteractsWithStaffModal;

    private const int MAX_SEARCH_LENGTH = 100;

    private const string PENDING_STATUS_FILTER = 'pending';

    public mixed $search = '';

    public mixed $statusFilter = '';

    /** Server-locked ULID of the invitation currently open in the details modal. */
    #[Locked]
    public ?string $viewingInvitationId = null;

    /** Whether the invitation details modal is visible. */
    public bool $showInvitationModal = false;

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Re-authorize staff directory access on every Livewire request.
     */
    public function boot(): void
    {
        // Ensure permissions team ID matches current school for policy checks
        if ($schoolId = CurrentSchool::id()) {
            setPermissionsTeamId($schoolId);
        }

        $this->authorize('viewAny', Membership::class);
    }

    /**
     * Normalize non-string search payloads, bound length, and clear filter caches whenever search changes.
     */
    public function updatedSearch(): void
    {
        $this->search = $this->clampSearch($this->search);

        $this->clearFilterCaches();
    }

    /**
     * Normalize non-string status payloads and clear filter caches whenever the status filter changes.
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

        $this->clearFilterCaches();
    }

    /**
     * Clear search and status filters for the staff table.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'statusFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Clear viewing state when the invitation details modal closes, or block unauthorized client opens.
     */
    public function updatedShowInvitationModal(mixed $value): void
    {
        $canViewInvitations = auth()->user()?->can('viewAny', Invitation::class) ?? false;

        if ($value !== true || ! $canViewInvitations || $this->viewingInvitationId === null) {
            $this->closeInvitationModal();
        }
    }

    /**
     * Open the read-only detail modal for an open invitation in the current school.
     */
    public function openInvitationModal(mixed $invitationId): void
    {
        $this->authorize('viewAny', Invitation::class);
        $invitation = $this->findSchoolInvitationOrFail($invitationId, onlyOpen: true);

        $this->viewingInvitationId = $invitation->id;
        $this->showInvitationModal = true;
        unset($this->viewingInvitation);
    }

    /**
     * Close the invitation details modal and clear its selected identifier.
     */
    public function closeInvitationModal(): void
    {
        $this->showInvitationModal = false;
        $this->viewingInvitationId = null;
        unset($this->viewingInvitation);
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

        if ($this->viewingInvitationId === $invitation->id) {
            $this->closeInvitationModal();
        }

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
     *
     * Memoized by hand because Livewire's computed cache never stores a null result. Only `id` and `name` are
     * loaded for the header, so do not call status(), isClosed(), or date helpers on the returned model.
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
     * Load all staff memberships for the current school.
     *
     * Excludes Parent and Student roles which are not considered staff.
     *
     * @return Collection<int, Membership>
     */
    #[Computed]
    public function memberships()
    {
        return Membership::query()
            ->where('school_id', $this->school->id)
            ->with(['user:id,name,email,mobile', 'user.roles'])
            ->withSchoolRole(SchoolRole::staffCases())
            ->orderBy('joined_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Load all open invitations (pending and expired) for the current school.
     *
     * @return Collection<int, Invitation>
     */
    #[Computed]
    public function openInvitations(): Collection
    {
        return Invitation::query()
            ->where('school_id', $this->school->id)
            ->open()
            ->latest('created_at')
            ->latest('id')
            ->get();
    }

    /**
     * Filter the current school's memberships for unified table display by search query and status filter.
     *
     * @return Collection<int, Membership>
     */
    #[Computed]
    public function filteredMemberships(): Collection
    {
        if ($this->isPendingStatusFilter()) {
            return collect();
        }

        $trimmedSearch = $this->normalizedSearch();
        $normalizedStatus = $this->normalizedStatusFilter();

        return $this->memberships
            ->filter(static function (Membership $membership) use ($trimmedSearch, $normalizedStatus): bool {
                if ($normalizedStatus instanceof MembershipStatus && $membership->status() !== $normalizedStatus) {
                    return false;
                }

                if ($trimmedSearch !== '') {
                    return str_contains(mb_strtolower($membership->user->name), $trimmedSearch)
                        || ($membership->user->email !== null && str_contains(mb_strtolower($membership->user->email), $trimmedSearch))
                        || ($membership->user->mobile !== null && str_contains(mb_strtolower($membership->user->mobile), $trimmedSearch));
                }

                return true;
            })
            ->values();
    }

    /**
     * Filter the current school's open invitations for unified table display by status filter and search query.
     *
     * @return Collection<int, Invitation>
     */
    #[Computed]
    public function filteredInvitations(): Collection
    {
        if ($this->normalizedStatusFilter() instanceof MembershipStatus) {
            return collect();
        }

        $trimmedSearch = $this->normalizedSearch();

        return $this->openInvitations
            ->filter(static function (Invitation $invitation) use ($trimmedSearch): bool {
                if ($trimmedSearch === '') {
                    return true;
                }

                return str_contains(mb_strtolower($invitation->name), $trimmedSearch)
                    || ($invitation->email !== null && str_contains(mb_strtolower($invitation->email), $trimmedSearch))
                    || ($invitation->mobile !== null && str_contains(mb_strtolower($invitation->mobile), $trimmedSearch));
            })
            ->values();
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
     * Build unified staff table rows from filtered memberships and open invitations.
     *
     * @return list<StaffRow>
     */
    #[Computed]
    public function staffs(): array
    {
        $rows = [];

        foreach ($this->filteredMemberships as $membership) {
            $email = $membership->user->email;
            $mobile = $membership->user->mobile;
            $isCurrentUser = auth()->id() === $membership->user_id;

            $rows[] = [
                'key' => 'membership-'.$membership->id,
                'row_test' => 'staff-row-'.$membership->id,
                'name' => $membership->user->name,
                'email' => $email !== null && trim($email) !== '' ? trim($email) : null,
                'mobile' => $mobile !== null && trim($mobile) !== '' ? trim($mobile) : null,
                'role' => $membership->staffRole(),
                'joined_label' => $membership->joined_at->timezone(IndianDate::TIMEZONE)->format('d M Y'),
                'membership' => $membership,
                'invitation' => null,
                'is_current_user' => $isCurrentUser,
            ];
        }

        foreach ($this->filteredInvitations as $invitation) {
            $email = $invitation->email;
            $mobile = $invitation->mobile;

            $rows[] = [
                'key' => 'invitation-'.$invitation->id,
                'row_test' => 'invitation-row-'.$invitation->id,
                'name' => $invitation->name,
                'email' => $email !== null && trim($email) !== '' ? trim($email) : null,
                'mobile' => $mobile !== null && trim($mobile) !== '' ? trim($mobile) : null,
                'role' => $invitation->role,
                'joined_label' => '—',
                'membership' => null,
                'invitation' => $invitation,
            ];
        }

        return $rows;
    }

    /**
     * Load the open invitation currently displayed inside the invitation details modal.
     */
    #[Computed]
    public function viewingInvitation(): ?Invitation
    {
        if (! $this->showInvitationModal || $this->viewingInvitationId === null || ! Str::isUlid($this->viewingInvitationId)) {
            return null;
        }

        return Invitation::query()
            ->where('school_id', $this->school->id)
            ->open()
            ->with('inviter:id,name')
            ->find($this->viewingInvitationId);
    }

    /**
     * Count pending (unexpired, unrevoked, unaccepted) invitations from the preloaded open invitations.
     */
    #[Computed]
    public function pendingInvitationCount(): int
    {
        return $this->openInvitations
            ->filter(static fn (Invitation $invitation): bool => $invitation->isPending())
            ->count();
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
     * Determine whether any table search or status filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->hasSearchFilter
            || $this->normalizedStatusFilter() instanceof MembershipStatus
            || $this->isPendingStatusFilter();
    }

    /**
     * Compute summary statistics for the current school's staff without extra queries.
     *
     * @return array{total_count: int, active_count: int, disabled_count: int, pending_invitations: int}
     */
    #[Computed]
    public function stats(): array
    {
        $memberships = $this->memberships;
        $activeCount = 0;
        $disabledCount = 0;

        foreach ($memberships as $membership) {
            if ($membership->isActive()) {
                $activeCount++;
            } else {
                $disabledCount++;
            }
        }

        return [
            'total_count' => $memberships->count(),
            'active_count' => $activeCount,
            'disabled_count' => $disabledCount,
            'pending_invitations' => $this->pendingInvitationCount,
        ];
    }

    /**
     * Determine whether the current user can create or update memberships in the current school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate || $this->canUpdateInCollection($this->memberships);
    }

    /**
     * Determine whether any visible row (membership or invitation) exposes an action control.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        return $this->filteredInvitations->isNotEmpty()
            || $this->canUpdateInCollection($this->filteredMemberships);
    }

    /**
     * Render the staff directory component view.
     */
    public function render(): View
    {
        return view('livewire.staff.index');
    }

    /**
     * Invalidate only table-filter computed caches when search or status filter state changes.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->filteredMemberships,
            $this->filteredInvitations,
            $this->staffs,
            $this->hasSearchFilter,
            $this->hasActiveFilters,
            $this->canActOnRows,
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
            $this->memberships,
            $this->openInvitations,
            $this->pendingInvitationCount,
            $this->viewingInvitation,
            $this->stats,
            $this->canCreate,
            $this->canManage,
            $this->assignableRoles,
        );
    }

    /**
     * Determine whether the current user can update at least one membership in the collection.
     *
     * Evaluates the school-level policy on each membership (excluding self) to find at least
     * one the user can edit. Disabled memberships can be edited to re-enable them
     * (mirrors Academic Year/Class pattern).
     *
     * @param  Collection<int, Membership>  $memberships
     */
    private function canUpdateInCollection(Collection $memberships): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($memberships as $membership) {
            if ($membership->user_id === $user->id) {
                continue;
            }

            if ($user->can('update', $membership)) {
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
