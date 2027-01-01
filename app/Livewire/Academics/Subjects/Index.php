<?php

namespace App\Livewire\Academics\Subjects;

use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Livewire\Concerns\InteractsWithTableSearch;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List and filter school subjects; adding and editing happen in the embedded SubjectFormModal.
 *
 * @property-read Collection<int, Subject> $subjects
 * @property-read Collection<int, Subject> $filteredSubjects
 * @property-read bool $hasActiveFilters
 * @property-read list<array{value: string, label: string}> $filterKindOptions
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

    public mixed $kindFilter = '';

    public mixed $statusFilter = '';

    /**
     * Enforce view authorization on initial mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Subject::class);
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
     * Normalize non-string category payloads and clear filter caches whenever the category filter changes.
     */
    public function updatedKindFilter(): void
    {
        $this->kindFilter = $this->normalizedKindFilter()->value ?? '';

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
     * Clear search, category, and status filters for the subjects table.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'kindFilter', 'statusFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Re-read the table after the subject modal saved, or found the edited subject changed elsewhere.
     */
    #[On(SubjectFormModal::SUBJECTS_CHANGED_EVENT)]
    public function refreshSubjects(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Get all subjects for the current school ordered with scholastic subjects before co-scholastic.
     *
     * @return Collection<int, Subject>
     */
    #[Computed]
    public function subjects(): Collection
    {
        return Subject::query()
            ->select(['id', 'school_id', 'name', 'code', 'kind', 'status'])
            ->ordered()
            ->get();
    }

    /**
     * Filter the current school's subjects for table display by search query, category, and status.
     *
     * @return Collection<int, Subject>
     */
    #[Computed]
    public function filteredSubjects(): Collection
    {
        $trimmedSearch = $this->normalizedSearch();
        $normalizedKind = $this->normalizedKindFilter();
        $normalizedStatus = $this->normalizedStatusFilter();

        return $this->subjects
            ->filter(static function (Subject $subject) use ($trimmedSearch, $normalizedKind, $normalizedStatus): bool {
                if ($normalizedKind instanceof SubjectKind && $subject->kind !== $normalizedKind) {
                    return false;
                }

                if ($normalizedStatus instanceof SubjectStatus && $subject->status !== $normalizedStatus) {
                    return false;
                }

                if ($trimmedSearch !== '') {
                    return str_contains(mb_strtolower($subject->name), $trimmedSearch)
                        || ($subject->code !== null
                            && str_contains(mb_strtolower($subject->code), $trimmedSearch));
                }

                return true;
            })
            ->values();
    }

    /**
     * Get the subject category options available for the table filter dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterKindOptions(): array
    {
        return SubjectKind::options();
    }

    /**
     * Get the status options available for the table filter dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterStatusOptions(): array
    {
        return SubjectStatus::options();
    }

    /**
     * Determine whether any table search, category, or status filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== ''
            || $this->normalizedKindFilter() instanceof SubjectKind
            || $this->normalizedStatusFilter() instanceof SubjectStatus;
    }

    /**
     * Determine whether the current user can create subjects.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Subject::class) ?? false;
    }

    /**
     * Determine whether the current user may manage subjects at all, which decides whether the modal is mounted.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', Subject::class) ?? false;
    }

    /**
     * Compute per-row action permissions once for the displayed subjects.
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

        foreach ($this->filteredSubjects as $subject) {
            $actions[$subject->id] = ['update' => $user->can('update', $subject)];
        }

        return $actions;
    }

    /**
     * Determine whether any displayed subject row exposes the Edit button.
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
     * Render the subjects tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.subjects.index');
    }

    /**
     * Invalidate only filter-dependent computed caches when filter inputs change.
     */
    private function clearFilterCaches(): void
    {
        unset(
            $this->filteredSubjects,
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
            $this->subjects,
            $this->canCreate,
            $this->canManage,
        );
    }

    /**
     * Normalize any client-supplied category filter safely to a valid SubjectKind enum case.
     */
    private function normalizedKindFilter(): ?SubjectKind
    {
        return is_string($this->kindFilter) ? SubjectKind::tryFrom(trim($this->kindFilter)) : null;
    }

    /**
     * Normalize any client-supplied status filter safely to a valid SubjectStatus enum case.
     */
    private function normalizedStatusFilter(): ?SubjectStatus
    {
        return is_string($this->statusFilter) ? SubjectStatus::tryFrom(trim($this->statusFilter)) : null;
    }
}
