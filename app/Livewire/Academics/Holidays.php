<?php

namespace App\Livewire\Academics;

use App\Enums\HolidayType;
use App\Livewire\Academics\Concerns\InteractsWithHolidayModal;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\User;
use App\Support\IndianDate;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Configure and filter declared school holidays within each academic year.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 * @property-read Collection<int, Holiday> $holidays
 * @property-read Collection<int, Holiday> $filteredHolidays
 * @property-read bool $hasActiveFilters
 * @property-read bool $canCreate
 * @property-read bool $canDelete
 * @property-read bool $canManage
 * @property-read bool $canActOnRows
 */
class Holidays extends Component
{
    use InteractsWithHolidayModal;

    private const int MAX_SEARCH_LENGTH = 100;

    public string $academic_year_id = '';

    public mixed $search = '';

    public mixed $typeFilter = '';

    private bool $selectedAcademicYearLoaded = false;

    private ?AcademicYear $resolvedSelectedAcademicYear = null;

    /**
     * Re-verify holiday-view permission on mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Holiday::class);
    }

    /**
     * Pre-select the current or most recent academic year on initial load.
     */
    public function mount(): void
    {
        $defaultYear = $this->academicYears->firstWhere('is_current', true)
            ?? $this->academicYears->first();

        $this->academic_year_id = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';
    }

    /**
     * Clear cached computed state and validation errors when switching academic years.
     */
    public function updatedAcademicYearId(): void
    {
        $this->resetValidation();
        $this->clearComputedCaches();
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
     * Normalize non-string type filter payloads and clear filter caches whenever the type filter updates.
     */
    public function updatedTypeFilter(): void
    {
        $this->typeFilter = $this->normalizedTypeFilter()->value ?? '';

        $this->clearFilterCaches();
    }

    /**
     * Clear search and type filters for the holidays table while preserving the selected academic year.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'typeFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Get all academic years in the current school ordered with current year first.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'closed_at'])
            ->orderByDesc('is_current')
            ->ordered()
            ->get();
    }

    /**
     * Get the currently selected academic year, memoizing null safely within the request.
     */
    #[Computed]
    public function selectedAcademicYear(): ?AcademicYear
    {
        if (! $this->selectedAcademicYearLoaded) {
            $this->resolvedSelectedAcademicYear = $this->academic_year_id !== '' && Str::isUlid($this->academic_year_id)
                ? $this->academicYears->firstWhere('id', $this->academic_year_id)
                : null;
            $this->selectedAcademicYearLoaded = true;
        }

        return $this->resolvedSelectedAcademicYear;
    }

    /**
     * Determine whether the selected academic year is closed and read-only.
     */
    #[Computed]
    public function isSelectedYearClosed(): bool
    {
        return $this->selectedAcademicYear?->isClosed() ?? false;
    }

    /**
     * Load planned holidays for the selected academic year ordered chronologically.
     *
     * @return Collection<int, Holiday>
     */
    #[Computed]
    public function holidays(): Collection
    {
        $selectedYear = $this->selectedAcademicYear;

        if (! $selectedYear instanceof AcademicYear) {
            return new Collection;
        }

        return Holiday::query()
            ->select(['id', 'school_id', 'academic_year_id', 'starts_on', 'ends_on', 'name', 'type', 'updated_at'])
            ->where('academic_year_id', $selectedYear->id)
            ->ordered()
            ->get();
    }

    /**
     * Filter the selected academic year's holidays for table display by search query and type.
     *
     * @return Collection<int, Holiday>
     */
    #[Computed]
    public function filteredHolidays(): Collection
    {
        $trimmedSearch = $this->normalizedSearch();
        $normalizedType = $this->normalizedTypeFilter();

        return $this->holidays
            ->filter(static function (Holiday $holiday) use ($trimmedSearch, $normalizedType): bool {
                if ($normalizedType instanceof HolidayType && $holiday->type !== $normalizedType) {
                    return false;
                }

                if ($trimmedSearch !== '') {
                    return str_contains(mb_strtolower($holiday->name), $trimmedSearch)
                        || str_contains(mb_strtolower($holiday->formattedDateRange()), $trimmedSearch)
                        || str_contains(mb_strtolower(IndianDate::format($holiday->starts_on)), $trimmedSearch)
                        || str_contains(mb_strtolower(IndianDate::format($holiday->ends_on)), $trimmedSearch)
                        || str_contains(mb_strtolower($holiday->formattedDuration()), $trimmedSearch)
                        || str_contains(mb_strtolower($holiday->type->label()), $trimmedSearch);
                }

                return true;
            })
            ->values();
    }

    /**
     * Determine whether any table search or type filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== '' || $this->normalizedTypeFilter() instanceof HolidayType;
    }

    /**
     * Determine whether the current user can create holidays.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Holiday::class) ?? false;
    }

    /**
     * Determine whether the current user can delete holidays in this school.
     */
    #[Computed]
    public function canDelete(): bool
    {
        return auth()->user()?->can('delete', Holiday::class) ?? false;
    }

    /**
     * Determine whether the current user can add or update holidays in this school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate || $this->canUpdateInCollection($this->holidays);
    }

    /**
     * Determine whether any displayed holiday row exposes edit or delete controls for the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($this->filteredHolidays as $holiday) {
            if ($user->can('update', $holiday) || $user->can('delete', $holiday)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Render the holidays tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.holidays');
    }

    /**
     * Invalidate only filter-dependent computed caches when search state changes.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->filteredHolidays,
            $this->hasActiveFilters,
            $this->canActOnRows,
        );
    }

    /**
     * Invalidate all cached computed properties after academic year change or holiday mutation.
     */
    protected function clearComputedCaches(): void
    {
        $this->selectedAcademicYearLoaded = false;
        $this->resolvedSelectedAcademicYear = null;
        $this->clearFilterCaches();

        unset(
            $this->academicYears,
            $this->selectedAcademicYear,
            $this->isSelectedYearClosed,
            $this->holidays,
            $this->canCreate,
            $this->canDelete,
            $this->canManage,
        );
    }

    /**
     * Determine whether the current user can update holidays in the given collection.
     *
     * @param  Collection<int, Holiday>  $holidays
     */
    private function canUpdateInCollection(Collection $holidays): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($holidays as $holiday) {
            if ($user->can('update', $holiday)) {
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
     * Normalize any client-supplied type filter safely to a valid HolidayType enum case.
     */
    private function normalizedTypeFilter(): ?HolidayType
    {
        return is_string($this->typeFilter) ? HolidayType::tryFrom(trim($this->typeFilter)) : null;
    }
}
