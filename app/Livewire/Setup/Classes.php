<?php

namespace App\Livewire\Setup;

use App\Actions\Classes\ReorderSchoolClasses;
use App\Enums\SchoolClassStatus;
use App\Livewire\Setup\Concerns\InteractsWithClassModal;
use App\Models\SchoolClass;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Manage school classes, sort order, and active or inactive status.
 *
 * @property-read Collection<int, SchoolClass> $classes
 * @property-read Collection<int, SchoolClass> $filteredClasses
 * @property-read bool $hasActiveFilters
 * @property-read array{total_count: int, active_count: int, inactive_count: int} $stats
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read bool $canActOnRows
 * @property-read bool $canReorder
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
        if (! is_string($this->statusFilter)) {
            $this->statusFilter = '';
        }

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
     * Persist a dragged class row's new position inside the current school's ordered list.
     */
    public function reorder(mixed $classId, mixed $position, ReorderSchoolClasses $reorderSchoolClasses): void
    {
        $schoolClass = $this->findSchoolClassOrFail($classId);
        $this->authorize('update', $schoolClass);

        if ($this->hasActiveFilters) {
            throw ValidationException::withMessages([
                'position' => __('Clear filters before reordering classes.'),
            ]);
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (is_int($position) && $position >= 0) {
            $normalizedPosition = $position;
        } elseif (is_string($position) && preg_match('/^\d+$/', $position) === 1) {
            $normalizedPosition = (int) $position;
        } else {
            throw ValidationException::withMessages([
                'position' => __('The class position is invalid.'),
            ]);
        }

        try {
            $reordered = $reorderSchoolClasses->handle($actor, $schoolClass, $normalizedPosition);
        } catch (ModelNotFoundException) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This class is no longer available.'));

            return;
        }

        $this->clearComputedCaches();

        if ($reordered) {
            Flux::toast(variant: 'success', text: __('Class order updated.'));
        }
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
                        || str_contains(mb_strtolower($schoolClass->short_name ?? ''), $trimmedSearch);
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
     * Compute total, active, and inactive class counts for the current school without extra queries.
     *
     * @return array{total_count: int, active_count: int, inactive_count: int}
     */
    #[Computed]
    public function stats(): array
    {
        $classes = $this->classes;
        $inactiveCount = 0;

        foreach ($classes as $schoolClass) {
            if ($schoolClass->isInactive()) {
                $inactiveCount++;
            }
        }

        $totalCount = $classes->count();

        return [
            'total_count' => $totalCount,
            'active_count' => $totalCount - $inactiveCount,
            'inactive_count' => $inactiveCount,
        ];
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
     * Determine whether drag-and-drop row reordering is active for the unfiltered list.
     */
    #[Computed]
    public function canReorder(): bool
    {
        return $this->canManage && ! $this->hasActiveFilters;
    }

    /**
     * Render the classes tab panel.
     */
    public function render(): View
    {
        return view('livewire.setup.classes');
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
            $this->canReorder,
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
            $this->stats,
            $this->canCreate,
            $this->canManage,
        );
    }

    /**
     * Determine whether the current user can update classes in the given collection with a single Gate check.
     *
     * Evaluates the school-level policy once on the first listed row rather than repeating Gate checks per row.
     *
     * @param  Collection<int, SchoolClass>  $classes
     */
    private function canUpdateInCollection(Collection $classes): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        $firstEditable = $classes->first();

        return $firstEditable instanceof SchoolClass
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
     * Normalize any client-supplied status filter safely to a valid SchoolClassStatus enum case.
     */
    private function normalizedStatusFilter(): ?SchoolClassStatus
    {
        return is_string($this->statusFilter) ? SchoolClassStatus::tryFrom(trim($this->statusFilter)) : null;
    }
}
