<?php

namespace App\Livewire\Setup;

use App\Enums\AcademicYearStatus;
use App\Livewire\Setup\Concerns\InteractsWithAcademicYearModal;
use App\Models\AcademicYear;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Manage school academic years, current-year switching, and closing confirmation.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read Collection<int, AcademicYear> $filteredAcademicYears
 * @property-read bool $hasActiveFilters
 * @property-read array{total_count: int, current_year_name: string|null, open_count: int} $stats
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read bool $canActOnRows
 * @property-read list<AcademicYearStatus> $statusOptions
 * @property-read bool $isClosingSelected
 * @property-read bool $willSwitchCurrentYear
 * @property-read string|null $endedWarningDate
 */
class AcademicYears extends Component
{
    use InteractsWithAcademicYearModal;

    /**
     * Browser event dispatched after a save that changes which academic year is current or renames the current year.
     */
    public const string ACADEMIC_YEAR_UPDATED_EVENT = 'academic-year-updated';

    private const int MAX_SEARCH_LENGTH = 100;

    public mixed $search = '';

    public mixed $statusFilter = '';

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
        if (! is_string($this->statusFilter)) {
            $this->statusFilter = '';
        }

        $this->clearFilterCaches();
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
     * Get the current school's academic years ordered newest first.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'closed_at'])
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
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

        return $this->academicYears
            ->filter(static function (AcademicYear $year) use ($trimmedSearch, $normalizedStatus): bool {
                if ($normalizedStatus instanceof AcademicYearStatus && $year->status() !== $normalizedStatus) {
                    return false;
                }

                if ($trimmedSearch !== '') {
                    return str_contains(mb_strtolower($year->name), $trimmedSearch);
                }

                return true;
            })
            ->values();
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
     * Compute summary statistics for the current school's academic years without extra queries.
     *
     * @return array{total_count: int, current_year_name: string|null, open_count: int}
     */
    #[Computed]
    public function stats(): array
    {
        $years = $this->academicYears;
        $currentYearName = null;
        $openCount = 0;

        foreach ($years as $year) {
            $status = $year->status();

            if ($status === AcademicYearStatus::Current && $currentYearName === null) {
                $currentYearName = $year->name;
            } elseif ($status === AcademicYearStatus::Open) {
                $openCount++;
            }
        }

        return [
            'total_count' => $years->count(),
            'current_year_name' => $currentYearName,
            'open_count' => $openCount,
        ];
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
     * Determine whether the current user can create or update academic years in the current school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate || $this->canUpdateInCollection($this->academicYears);
    }

    /**
     * Determine whether any listed row exposes the Edit button for the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        return $this->canUpdateInCollection($this->filteredAcademicYears);
    }

    /**
     * Render the academic years tab panel.
     */
    public function render(): View
    {
        return view('livewire.setup.academic-years');
    }

    /**
     * Invalidate only table-filter computed caches when search or status filter state changes.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->filteredAcademicYears,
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
            $this->academicYears,
            $this->stats,
            $this->canCreate,
            $this->canManage,
        );
    }

    /**
     * Determine whether the current user can update at least one editable academic year in the collection.
     *
     * Evaluates the school-level policy once on the first non-closed row rather than repeating Gate checks per row.
     *
     * @param  Collection<int, AcademicYear>  $years
     */
    private function canUpdateInCollection(Collection $years): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        $firstEditable = $years->first(
            static fn (AcademicYear $academicYear): bool => ! $academicYear->isClosed(),
        );

        return $firstEditable instanceof AcademicYear
            && $user->can('update', $firstEditable);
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
     * Normalize any client-supplied status filter safely to a valid AcademicYearStatus enum case.
     */
    private function normalizedStatusFilter(): ?AcademicYearStatus
    {
        return is_string($this->statusFilter) ? AcademicYearStatus::tryFrom(trim($this->statusFilter)) : null;
    }
}
