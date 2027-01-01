<?php

namespace App\Livewire\Academics\Classes;

use App\Enums\SchoolClassStatus;
use App\Livewire\Concerns\InteractsWithTableSearch;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List and filter school classes; adding and editing happen in the embedded ClassFormModal.
 *
 * @property-read Collection<int, SchoolClass> $classes
 * @property-read Collection<int, SchoolClass> $filteredClasses
 * @property-read bool $hasActiveFilters
 * @property-read list<array{value: string, label: string}> $filterStatusOptions
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read array<string, array{update: bool}> $rowActions
 * @property-read bool $canActOnRows
 */
class Index extends Component
{
    use InteractsWithTableSearch;

    public mixed $search = '';

    public mixed $statusFilter = '';

    /**
     * Re-verify class-view permission on mount and every subsequent Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', SchoolClass::class);
    }

    /**
     * Normalize non-string search payloads, bound length, and clear filter caches whenever search updates.
     */
    public function updatedSearch(): void
    {
        $this->search = $this->clampSearch($this->search);

        $this->clearFilterCaches();
    }

    /**
     * Normalize non-string status payloads and clear filter caches whenever the status filter updates.
     */
    public function updatedStatusFilter(): void
    {
        $this->statusFilter = $this->normalizedStatusFilter()->value ?? '';

        $this->clearFilterCaches();
    }

    /**
     * Clear search and status filters for the classes table.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'statusFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Re-read the table after the class modal saved, or found the edited class changed elsewhere.
     */
    #[On(ClassFormModal::CLASSES_CHANGED_EVENT)]
    public function refreshClasses(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Get all classes for the current school ordered by sort order.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function classes(): Collection
    {
        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'short_name', 'sort_order', 'status'])
            ->ordered()
            ->get();
    }

    /**
     * Filter the current school's classes for table display by search query and lifecycle status.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function filteredClasses(): Collection
    {
        $trimmedSearch = $this->normalizedSearch();
        $normalizedStatus = $this->normalizedStatusFilter();

        return $this->classes
            ->filter(static function (SchoolClass $schoolClass) use ($trimmedSearch, $normalizedStatus): bool {
                if ($normalizedStatus instanceof SchoolClassStatus && $schoolClass->status !== $normalizedStatus) {
                    return false;
                }

                if ($trimmedSearch !== '') {
                    return str_contains(mb_strtolower($schoolClass->name), $trimmedSearch)
                        || ($schoolClass->short_name !== null
                            && str_contains(mb_strtolower($schoolClass->short_name), $trimmedSearch));
                }

                return true;
            })
            ->values();
    }

    /**
     * Get the status options available for the table filter dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterStatusOptions(): array
    {
        return SchoolClassStatus::options();
    }

    /**
     * Determine whether any table search or status filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== '' || $this->normalizedStatusFilter() instanceof SchoolClassStatus;
    }

    /**
     * Determine whether the current user can add classes.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', SchoolClass::class) ?? false;
    }

    /**
     * Determine whether the current user may edit classes, which shows Edit buttons and embeds the form modal.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', SchoolClass::class) ?? false;
    }

    /**
     * Compute per-row action permissions once for the displayed classes.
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

        foreach ($this->filteredClasses as $schoolClass) {
            $actions[$schoolClass->id] = ['update' => $user->can('update', $schoolClass)];
        }

        return $actions;
    }

    /**
     * Determine whether any displayed class row exposes the Edit button.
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
     * Render the classes tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.classes.index');
    }

    /**
     * Invalidate only filter-dependent computed caches when search or status filter state changes.
     */
    private function clearFilterCaches(): void
    {
        unset(
            $this->filteredClasses,
            $this->hasActiveFilters,
            $this->rowActions,
            $this->canActOnRows,
        );
    }

    /**
     * Invalidate all request-cached computed properties after any mutation.
     */
    private function clearComputedCaches(): void
    {
        $this->clearFilterCaches();

        unset(
            $this->classes,
            $this->canCreate,
            $this->canManage,
        );
    }

    /**
     * Normalize any client-supplied status filter safely to a valid SchoolClassStatus enum case.
     */
    private function normalizedStatusFilter(): ?SchoolClassStatus
    {
        return is_string($this->statusFilter) ? SchoolClassStatus::tryFrom(trim($this->statusFilter)) : null;
    }
}
