<?php

namespace App\Livewire\Academics\AcademicYears;

use App\Enums\AcademicYearStatus;
use App\Livewire\Concerns\InteractsWithTableSearch;
use App\Models\AcademicYear;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List and filter school academic years; adding, editing, and closing happen in the embedded AcademicYearFormModal.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read Collection<int, AcademicYear> $filteredAcademicYears
 * @property-read bool $hasActiveFilters
 * @property-read list<array{value: string, label: string}> $filterStatusOptions
 * @property-read array{column: string, direction: 'asc'|'desc'} $sortState
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read bool $canReopen
 * @property-read array<string, array{update: bool, reopen: bool}> $rowActions
 * @property-read bool $canActOnRows
 */
class Index extends Component
{
    use InteractsWithTableSearch;

    public const string SORT_NAME = 'name';

    /** @var list<string> */
    private const array SORTABLE_COLUMNS = [
        self::SORT_NAME,
    ];

    public mixed $search = '';

    public mixed $statusFilter = '';

    public mixed $sortBy = self::SORT_NAME;

    public mixed $sortDirection = 'desc';

    /**
     * Enforce view authorization on initial mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AcademicYear::class);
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
        $this->statusFilter = $this->normalizedStatusFilter()->value ?? '';

        $this->clearFilterCaches();
    }

    /**
     * Keep only a sortable column and clear filter caches whenever the sort column changes.
     */
    public function updatedSortBy(): void
    {
        $this->sortBy = $this->normalizedSortBy();

        $this->clearFilterCaches();
    }

    /**
     * Keep only asc or desc and clear filter caches whenever the sort direction changes.
     */
    public function updatedSortDirection(): void
    {
        $this->sortDirection = $this->normalizedSortDirection();

        $this->clearFilterCaches();
    }

    /**
     * Toggle sorting direction for the active column, or switch to the requested sortable column ascending.
     */
    public function sort(mixed $column): void
    {
        if (! is_string($column) || ! in_array($column, self::SORTABLE_COLUMNS, true)) {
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

        $this->clearFilterCaches();
    }

    /**
     * Return the validated, normalized sort column and direction for sorting and rendering.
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
     * Clear search and status filters for the academic years table.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'statusFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Re-read the table after the academic year modal saved, or found the edited year changed elsewhere.
     */
    #[On(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT)]
    public function refreshAcademicYears(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Get the current school's academic years ordered newest first.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'closed_at'])
            ->ordered()
            ->get();
    }

    /**
     * Filter the current school's academic years for table display by search query and lifecycle status.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function filteredAcademicYears(): Collection
    {
        $trimmedSearch = $this->normalizedSearch();
        $normalizedStatus = $this->normalizedStatusFilter();
        $sort = $this->sortState;

        $filtered = $this->academicYears
            ->filter(static function (AcademicYear $year) use ($trimmedSearch, $normalizedStatus): bool {
                if ($normalizedStatus instanceof AcademicYearStatus && $year->status() !== $normalizedStatus) {
                    return false;
                }

                if ($trimmedSearch !== '') {
                    return str_contains(mb_strtolower($year->name), $trimmedSearch);
                }

                return true;
            });

        if ($sort['column'] === self::SORT_NAME) {
            $filtered = $sort['direction'] === 'asc'
                ? $filtered->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                : $filtered->sortByDesc('name', SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $filtered->values();
    }

    /**
     * Get the status options available for the table filter dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterStatusOptions(): array
    {
        return AcademicYearStatus::options();
    }

    /**
     * Determine whether any table search or status filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== '' || $this->normalizedStatusFilter() instanceof AcademicYearStatus;
    }

    /**
     * Determine whether the current user can create academic years in the current school.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', AcademicYear::class) ?? false;
    }

    /**
     * Determine whether the current user may edit academic years, which shows Edit buttons and embeds the form modal.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', AcademicYear::class) ?? false;
    }

    /**
     * Determine whether the current user may reopen closed years, which decides whether the reopen modal is mounted.
     */
    #[Computed]
    public function canReopen(): bool
    {
        return auth()->user()?->can('reopen', AcademicYear::class) ?? false;
    }

    /**
     * Compute per-row action permissions once for the displayed years; closed years are read-only unless reopened.
     *
     * @return array<string, array{update: bool, reopen: bool}>
     */
    #[Computed]
    public function rowActions(): array
    {
        $user = auth()->user();

        $canManage = $this->canManage;
        $canReopen = $this->canReopen;

        if (! $user instanceof User || (! $canManage && ! $canReopen)) {
            return [];
        }

        $actions = [];

        foreach ($this->filteredAcademicYears as $academicYear) {
            $actions[$academicYear->id] = [
                'update' => $canManage && ! $academicYear->isClosed() && $user->can('update', $academicYear),
                'reopen' => $canReopen && $academicYear->isClosed() && $user->can('reopen', $academicYear),
            ];
        }

        return $actions;
    }

    /**
     * Determine whether any displayed academic year row exposes the Edit or Reopen button.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        foreach ($this->rowActions as $flags) {
            if ($flags['update'] || $flags['reopen']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Render the academic years tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.academic-years.index');
    }

    /**
     * Invalidate only table-filter computed caches when search or status filter state changes.
     */
    private function clearFilterCaches(): void
    {
        unset(
            $this->filteredAcademicYears,
            $this->hasActiveFilters,
            $this->sortState,
            $this->rowActions,
            $this->canActOnRows,
        );
    }

    /**
     * Invalidate all request-cached computed properties before re-rendering.
     */
    private function clearComputedCaches(): void
    {
        $this->clearFilterCaches();

        unset(
            $this->academicYears,
            $this->canCreate,
            $this->canManage,
            $this->canReopen,
        );
    }

    /**
     * Normalize any client-supplied status filter safely to a valid AcademicYearStatus enum case.
     */
    private function normalizedStatusFilter(): ?AcademicYearStatus
    {
        return is_string($this->statusFilter) ? AcademicYearStatus::tryFrom(trim($this->statusFilter)) : null;
    }

    /**
     * Get the selected sort column, falling back to name for invalid values.
     */
    private function normalizedSortBy(): string
    {
        if (is_string($this->sortBy) && in_array($this->sortBy, self::SORTABLE_COLUMNS, true)) {
            return $this->sortBy;
        }

        return self::SORT_NAME;
    }

    /**
     * Get the selected sort direction, falling back to descending for invalid values.
     *
     * @return 'asc'|'desc'
     */
    private function normalizedSortDirection(): string
    {
        return $this->sortDirection === 'asc' ? 'asc' : 'desc';
    }
}
