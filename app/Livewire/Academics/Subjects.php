<?php

namespace App\Livewire\Academics;

use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Livewire\Academics\Concerns\InteractsWithSubjectModal;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Manage school subjects, categories, and active or inactive status.
 *
 * @property-read Collection<int, Subject> $subjects
 * @property-read Collection<int, Subject> $filteredSubjects
 * @property-read bool $hasActiveFilters
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read bool $canActOnRows
 * @property-read list<SubjectKind> $subjectKinds
 * @property-read list<SubjectStatus> $statusOptions
 * @property-read bool $willInactivateSubject
 */
class Subjects extends Component
{
    use InteractsWithSubjectModal;

    private const int MAX_SEARCH_LENGTH = 100;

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
     * Determine whether the current user can create or edit subjects in this school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate || $this->canUpdateInCollection($this->subjects);
    }

    /**
     * Determine whether any displayed subject row exposes edit controls to the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        return $this->canUpdateInCollection($this->filteredSubjects);
    }

    /**
     * Render the subjects tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.subjects');
    }

    /**
     * Invalidate only filter-dependent computed caches when filter inputs change.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->filteredSubjects,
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
            $this->subjects,
            $this->canCreate,
            $this->canManage,
        );
    }

    /**
     * Determine whether the current user can update any subject in the given collection.
     *
     * Stops as soon as one row passes authorization rather than repeating Gate checks for every row.
     *
     * @param  Collection<int, Subject>  $subjects
     */
    private function canUpdateInCollection(Collection $subjects): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($subjects as $subject) {
            if ($user->can('update', $subject)) {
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
