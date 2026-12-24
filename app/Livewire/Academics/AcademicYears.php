<?php

namespace App\Livewire\Academics;

use App\Enums\AcademicYearStatus;
use App\Livewire\Academics\Concerns\InteractsWithAcademicsTableFilters;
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
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read array<string, array{update: bool}> $rowActions
 * @property-read bool $canActOnRows
 */
class AcademicYears extends Component
{
    use InteractsWithAcademicsTableFilters;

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
        $this->statusFilter = $this->normalizedStatusFilter()->value ?? '';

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
     * Determine whether the current user can create academic years in the current school.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', AcademicYear::class) ?? false;
    }

    /**
     * Determine whether the current user may manage academic years at all, which decides whether the modal is mounted.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', AcademicYear::class) ?? false;
    }

    /**
     * Compute per-row action permissions once for the displayed years; closed years are read-only.
     *
     * @return array<string, array{update: bool}>
     */
    #[Computed]
    public function rowActions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $this->canManage) {
            return [];
        }

        $actions = [];

        foreach ($this->filteredAcademicYears as $academicYear) {
            $actions[$academicYear->id] = ['update' => ! $academicYear->isClosed() && $user->can('update', $academicYear)];
        }

        return $actions;
    }

    /**
     * Determine whether any displayed academic year row exposes the Edit button.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        foreach ($this->rowActions as $flags) {
            if ($flags['update']) {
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
        return view('livewire.academics.academic-years');
    }

    /**
     * Invalidate only table-filter computed caches when search or status filter state changes.
     */
    private function clearFilterCaches(): void
    {
        unset(
            $this->filteredAcademicYears,
            $this->hasActiveFilters,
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
        );
    }

    /**
     * Normalize any client-supplied status filter safely to a valid AcademicYearStatus enum case.
     */
    private function normalizedStatusFilter(): ?AcademicYearStatus
    {
        return is_string($this->statusFilter) ? AcademicYearStatus::tryFrom(trim($this->statusFilter)) : null;
    }
}
