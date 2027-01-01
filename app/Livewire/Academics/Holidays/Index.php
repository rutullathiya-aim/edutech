<?php

namespace App\Livewire\Academics\Holidays;

use App\Actions\Holidays\DeleteHoliday;
use App\Enums\HolidayType;
use App\Livewire\Academics\Concerns\InteractsWithAcademicYearSelector;
use App\Livewire\Concerns\InteractsWithTableSearch;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List, filter, and delete the holidays of one academic year; adding and editing happen in the embedded HolidayFormModal.
 *
 * @property-read Collection<int, Holiday> $holidays
 * @property-read Collection<int, Holiday> $filteredHolidays
 * @property-read bool $hasActiveFilters
 * @property-read list<array{value: string, label: string}> $filterTypeOptions
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read array<string, array{update: bool, delete: bool}> $rowActions
 * @property-read bool $canActOnRows
 */
class Index extends Component
{
    use InteractsWithAcademicYearSelector, InteractsWithTableSearch;

    public mixed $search = '';

    public mixed $typeFilter = '';

    /** Server-locked ULID of the holiday targeted for deletion. */
    #[Locked]
    public ?string $deletingId = null;

    /** Server-locked display label for the delete confirmation modal. */
    #[Locked]
    public ?string $deletingLabel = null;

    /** Server-locked optimistic-concurrency token checked on delete. */
    #[Locked]
    public ?string $deletingVersion = null;

    /** Whether the delete confirmation modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showDeleteModal = false;

    /**
     * Re-verify holiday-view permission on mount and every subsequent Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Holiday::class);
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
     * Re-read the table after the holiday modal saved, or found the edited holiday changed elsewhere.
     */
    #[On(HolidayFormModal::HOLIDAYS_CHANGED_EVENT)]
    public function refreshHolidays(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Clear delete confirmation state when the modal closes, or block unauthorized client opens.
     */
    public function updatedShowDeleteModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManage || $this->deletingId === null || $this->isSelectedYearClosed) {
            $this->resetDeleteModal();
        }
    }

    /**
     * Open the confirmation modal before deleting a holiday in an open academic year.
     */
    public function confirmDelete(mixed $holidayId): void
    {
        // Enforce manageAny (403) before validating ID format or running the scoped lookup (404).
        $this->authorize('manageAny', Holiday::class);

        $holiday = $this->findSchoolHolidayOrFail($holidayId);
        $this->authorize('delete', $holiday);

        if ($holiday->academicYear->isClosed()) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __(DeleteHoliday::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->deletingId = $holiday->id;
        $this->deletingLabel = "{$holiday->name} ({$holiday->formattedDateRange()})";
        $this->deletingVersion = $holiday->versionToken();
        $this->showDeleteModal = true;
    }

    /**
     * Delete the holiday targeted by the confirmation modal.
     */
    public function delete(DeleteHoliday $deleteHoliday): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('manageAny', Holiday::class);

        if ($this->deletingId === null) {
            $this->resetDeleteModal();

            return;
        }

        try {
            $holiday = $this->findSchoolHolidayOrFail($this->deletingId);
            $deleteHoliday->handle($actor, $holiday, $this->deletingVersion);
        } catch (ModelNotFoundException) {
            $this->finishDelete();
            Flux::toast(variant: 'danger', text: __('This holiday no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $this->finishDelete();

            $message = collect($exception->errors())->flatten()->first();
            Flux::toast(variant: 'danger', text: is_string($message) ? $message : __('Unable to remove holiday.'));

            return;
        }

        $this->finishDelete();
        Flux::toast(variant: 'success', text: __('Holiday removed.'));
    }

    /**
     * Load the holidays of the selected academic year ordered chronologically.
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
            ->select(['id', 'school_id', 'academic_year_id', 'starts_on', 'ends_on', 'name', 'type'])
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
     * Get the holiday type options available for the table filter dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterTypeOptions(): array
    {
        return HolidayType::options();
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
     * Determine whether the current user can add holidays.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Holiday::class) ?? false;
    }

    /**
     * Determine whether the current user may manage holidays at all, which decides whether the modals are mounted.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', Holiday::class) ?? false;
    }

    /**
     * Compute per-row update/delete permissions once for the displayed holidays.
     *
     * @return array<string, array{update: bool, delete: bool}>
     */
    #[Computed]
    public function rowActions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $this->canManage) {
            return [];
        }

        $actions = [];

        foreach ($this->filteredHolidays as $holiday) {
            $actions[$holiday->id] = [
                'update' => $user->can('update', $holiday),
                'delete' => $user->can('delete', $holiday),
            ];
        }

        return $actions;
    }

    /**
     * Determine whether any displayed holiday row exposes edit or delete controls for the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        foreach ($this->rowActions as $flags) {
            if ($flags['update'] || $flags['delete']) {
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
        return view('livewire.academics.holidays.index');
    }

    /**
     * Invalidate only filter-dependent computed caches when search state changes.
     */
    private function clearFilterCaches(): void
    {
        unset(
            $this->filteredHolidays,
            $this->hasActiveFilters,
            $this->rowActions,
            $this->canActOnRows,
        );
    }

    /**
     * Invalidate all cached computed properties after an academic year change or holiday mutation.
     */
    protected function clearComputedCaches(): void
    {
        $this->clearAcademicYearSelectorCaches();
        $this->clearFilterCaches();

        unset(
            $this->holidays,
            $this->canCreate,
            $this->canManage,
        );
    }

    /**
     * Close the delete confirmation and re-read the table.
     */
    private function finishDelete(): void
    {
        $this->resetDeleteModal();
        $this->clearComputedCaches();
    }

    /**
     * Clear pending delete confirmation state.
     */
    private function resetDeleteModal(): void
    {
        $this->reset(['deletingId', 'deletingLabel', 'deletingVersion']);
        $this->showDeleteModal = false;
    }

    /**
     * Resolve a holiday belonging to the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<Holiday>
     */
    private function findSchoolHolidayOrFail(mixed $holidayId): Holiday
    {
        $trimmedId = is_string($holidayId) ? trim($holidayId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Holiday::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->with('academicYear:id,school_id,closed_at')
            ->firstOrFail();
    }

    /**
     * Normalize any client-supplied type filter safely to a valid HolidayType enum case.
     */
    private function normalizedTypeFilter(): ?HolidayType
    {
        return is_string($this->typeFilter) ? HolidayType::tryFrom(trim($this->typeFilter)) : null;
    }
}
