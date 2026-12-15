<?php

namespace App\Livewire\Academics;

use App\Enums\SchoolClassStatus;
use App\Livewire\Academics\Concerns\InteractsWithClassModal;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Manage school classes, sort order, and active or inactive status.
 *
 * @property-read Collection<int, SchoolClass> $classes
 * @property-read Collection<int, SchoolClass> $filteredClasses
 * @property-read bool $hasActiveFilters
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read bool $canActOnRows
 * @property-read list<SchoolClassStatus> $statusOptions
 * @property-read bool $willInactivateClass
 */
class Classes extends Component
{
    use InteractsWithClassModal;

    private const int MAX_SEARCH_LENGTH = 100;

    public mixed $search = '';

    public mixed $statusFilter = '';

    /**
     * Re-verify class-view permission on mount and every subsequent Livewire hydration request.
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
     * Determine whether any table search or status filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== '' || $this->normalizedStatusFilter() instanceof SchoolClassStatus;
    }

    /**
     * Determine whether the current user can create new classes.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', SchoolClass::class) ?? false;
    }

    /**
     * Determine whether the current user can create or update classes in this school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate || $this->canUpdateInCollection($this->classes);
    }

    /**
     * Determine whether any class row edit action is available for the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        return $this->canUpdateInCollection($this->filteredClasses);
    }

    /**
     * Render the classes tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.classes');
    }

    /**
     * Invalidate only filter-dependent computed caches when search or status filter state changes.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->filteredClasses,
            $this->hasActiveFilters,
            $this->canActOnRows,
        );
    }

    /**
     * Invalidate all request-cached computed properties after any mutation.
     */
    protected function clearComputedCaches(): void
    {
        $this->clearFilterCaches();
        $this->clearModalComputedCaches();

        unset(
            $this->classes,
            $this->canCreate,
            $this->canManage,
        );
    }

    /**
     * Determine whether the current user can update any class in the given collection.
     *
     * Stops as soon as one row passes authorization rather than repeating Gate checks for every row.
     *
     * @param  Collection<int, SchoolClass>  $classes
     */
    private function canUpdateInCollection(Collection $classes): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($classes as $schoolClass) {
            if ($user->can('update', $schoolClass)) {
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
     * Normalize any client-supplied status filter safely to a valid SchoolClassStatus enum case.
     */
    private function normalizedStatusFilter(): ?SchoolClassStatus
    {
        return is_string($this->statusFilter) ? SchoolClassStatus::tryFrom(trim($this->statusFilter)) : null;
    }
}
