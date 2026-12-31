<?php

namespace App\Livewire\Academics\Sections;

use App\Actions\Sections\DeleteSection;
use App\Enums\EnrollmentStatus;
use App\Enums\MembershipStatus;
use App\Livewire\Academics\Concerns\InteractsWithAcademicYearSelector;
use App\Livewire\Concerns\InteractsWithTableSearch;
use App\Models\AcademicYear;
use App\Models\Membership;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List, filter, and delete the sections of one academic year; adding and editing happen in the embedded SectionFormModal.
 *
 * @property-read Collection<int, SchoolClass> $classes
 * @property-read Collection<int, SchoolClass> $filterClasses
 * @property-read Collection<int, Section> $sections
 * @property-read Collection<int, Section> $filteredSections
 * @property-read bool $hasActiveFilters
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read bool $canViewStaff
 * @property-read array<string, array{update: bool, delete: bool}> $rowActions
 * @property-read bool $canActOnRows
 * @property-read array<string, array{staff_membership_id: string|null, is_active: bool}> $classTeacherMemberships
 * @property-read list<string> $disabledClassTeacherUserIds
 */
class Index extends Component
{
    use InteractsWithAcademicYearSelector, InteractsWithTableSearch;

    public mixed $search = '';

    public mixed $classFilter = '';

    /** Server-locked ULID of the section targeted for deletion. */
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
     * Re-verify section-view permission on mount and every subsequent Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Section::class);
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
     * Normalize non-string class filter payloads and clear filter caches whenever the class filter updates.
     */
    public function updatedClassFilter(): void
    {
        $this->classFilter = $this->normalizedClassFilter();

        $this->clearFilterCaches();
    }

    /**
     * Clear search and class filters for the sections table while preserving the selected academic year.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'classFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Re-read the table after the section modal saved, or found the edited section changed elsewhere.
     */
    #[On(SectionFormModal::SECTIONS_CHANGED_EVENT)]
    public function refreshSections(): void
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
     * Open the confirmation modal before deleting a section in an open academic year.
     */
    public function confirmDelete(mixed $sectionId): void
    {
        // Enforce manageAny (403) before validating ID format or running the scoped lookup (404).
        $this->authorize('manageAny', Section::class);

        $section = $this->findSchoolSectionOrFail($sectionId);
        $this->authorize('delete', $section);

        if ($section->academicYear->isClosed()) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __(DeleteSection::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->deletingId = $section->id;
        $this->deletingLabel = "{$section->schoolClass->name} - {$section->name}";
        $this->deletingVersion = $section->versionToken();
        $this->showDeleteModal = true;
    }

    /**
     * Delete the section targeted by the confirmation modal.
     */
    public function delete(DeleteSection $deleteSection): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('manageAny', Section::class);

        if ($this->deletingId === null) {
            $this->resetDeleteModal();

            return;
        }

        try {
            $section = $this->findSchoolSectionOrFail($this->deletingId);
            $deleteSection->handle($actor, $section, $this->deletingVersion);
        } catch (ModelNotFoundException) {
            $this->finishDelete();
            Flux::toast(variant: 'danger', text: __('This section no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $this->finishDelete();

            $message = collect($exception->errors())->flatten()->first();
            Flux::toast(variant: 'danger', text: is_string($message) ? $message : __('Unable to delete section.'));

            return;
        }

        $this->finishDelete();
        Flux::toast(variant: 'success', text: __('Section deleted.'));
    }

    /**
     * Get all classes for the current school ordered by display sort order.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function classes(): Collection
    {
        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'sort_order', 'status'])
            ->ordered()
            ->get();
    }

    /**
     * Get classes for the toolbar filter: all active classes plus any inactive class with sections in this year.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function filterClasses(): Collection
    {
        $usedClassIds = $this->sections
            ->pluck('class_id')
            ->flip()
            ->all();

        return $this->classes
            ->filter(static fn (SchoolClass $schoolClass): bool => $schoolClass->isActive() || array_key_exists($schoolClass->id, $usedClassIds))
            ->values();
    }

    /**
     * Load all sections for the selected academic year with their active student counts, ordered by class sort order then section name.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        $selectedYear = $this->selectedAcademicYear;

        if (! $selectedYear instanceof AcademicYear) {
            return new Collection;
        }

        return Section::query()
            ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'name', 'room', 'class_teacher_user_id'])
            ->where('academic_year_id', $selectedYear->id)
            ->withCount(['enrollments as students_count' => static function ($query): void {
                $query->where('status', EnrollmentStatus::Active);
            }])
            ->with([
                'schoolClass:id,name,sort_order,status',
                'classTeacher:id,name,avatar_path',
            ])
            ->ordered()
            ->get()
            ->sortBy(static fn (Section $section): array => [
                $section->schoolClass->sort_order,
                mb_strtolower($section->schoolClass->name),
                mb_strtolower($section->name),
                $section->id,
            ])
            ->values();
    }

    /**
     * Filter the selected academic year's sections for table display by search query and class filter.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function filteredSections(): Collection
    {
        $trimmedSearch = $this->normalizedSearch();
        $selectedClassId = $this->normalizedClassFilter();

        return $this->sections
            ->filter(static function (Section $section) use ($trimmedSearch, $selectedClassId): bool {
                if ($selectedClassId !== '' && $section->class_id !== $selectedClassId) {
                    return false;
                }

                if ($trimmedSearch !== '') {
                    return str_contains(mb_strtolower($section->name), $trimmedSearch)
                        || str_contains(mb_strtolower($section->schoolClass->name), $trimmedSearch)
                        || str_contains(mb_strtolower($section->room ?? ''), $trimmedSearch);
                }

                return true;
            })
            ->values();
    }

    /**
     * Determine whether any table search or class filter is currently active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== '' || $this->normalizedClassFilter() !== '';
    }

    /**
     * Determine whether the current user can add sections.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Section::class) ?? false;
    }

    /**
     * Determine whether the current user may manage sections at all, which decides whether the modals are mounted.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', Section::class) ?? false;
    }

    /**
     * Determine whether the current user may open staff profiles linked from the class teacher column.
     */
    #[Computed]
    public function canViewStaff(): bool
    {
        return auth()->user()?->can('viewAny', Membership::class) ?? false;
    }

    /**
     * Compute per-row update and delete permissions once for the displayed sections.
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

        foreach ($this->filteredSections as $section) {
            $actions[$section->id] = [
                'update' => $user->can('update', $section),
                'delete' => $user->can('delete', $section),
            ];
        }

        return $actions;
    }

    /**
     * Determine whether any listed section row exposes edit or delete controls for the current user.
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
     * Load school staff membership IDs and active-staff status for assigned class teachers in a single query.
     *
     * @return array<string, array{staff_membership_id: string|null, is_active: bool}>
     */
    #[Computed]
    public function classTeacherMemberships(): array
    {
        $assignedIds = $this->filteredSections
            ->pluck('class_teacher_user_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();

        if ($assignedIds === []) {
            return [];
        }

        $schoolId = CurrentSchool::idOrFail();

        $memberships = Membership::query()
            ->leftJoin('staff_profiles', static function (JoinClause $join) use ($schoolId): void {
                $join->on('staff_profiles.membership_id', '=', 'memberships.id')
                    ->where('staff_profiles.school_id', '=', $schoolId);
            })
            ->where('memberships.school_id', $schoolId)
            ->whereIn('memberships.user_id', $assignedIds)
            ->get([
                'memberships.id',
                'memberships.user_id',
                'memberships.status',
                'staff_profiles.id as staff_profile_id',
                'staff_profiles.status as staff_profile_status',
            ]);

        /** @var array<string, array{staff_membership_id: string|null, is_active: bool}> $result */
        $result = [];

        foreach ($memberships as $membership) {
            $staffProfileId = $membership->getAttribute('staff_profile_id');
            $hasStaffProfile = is_string($staffProfileId) && $staffProfileId !== '';
            $staffProfileStatus = $membership->getAttribute('staff_profile_status');

            $result[$membership->user_id] = [
                'staff_membership_id' => $hasStaffProfile ? $membership->id : null,
                'is_active' => $hasStaffProfile
                    && $membership->status === MembershipStatus::Active
                    && $staffProfileStatus === MembershipStatus::Active->value,
            ];
        }

        return $result;
    }

    /**
     * Resolve which assigned class teachers on the visible table rows are no longer effectively active staff.
     *
     * @return list<string>
     */
    #[Computed]
    public function disabledClassTeacherUserIds(): array
    {
        $assignedIds = $this->filteredSections
            ->pluck('class_teacher_user_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();

        if ($assignedIds === []) {
            return [];
        }

        $memberships = $this->classTeacherMemberships;
        $disabledIds = [];

        foreach ($assignedIds as $userId) {
            if (! ($memberships[$userId]['is_active'] ?? false)) {
                $disabledIds[] = $userId;
            }
        }

        return $disabledIds;
    }

    /**
     * Render the sections tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.sections.index');
    }

    /**
     * Invalidate only filter-dependent computed caches when search or class filter state changes.
     */
    private function clearFilterCaches(): void
    {
        unset(
            $this->filteredSections,
            $this->hasActiveFilters,
            $this->rowActions,
            $this->canActOnRows,
            $this->classTeacherMemberships,
            $this->disabledClassTeacherUserIds,
        );
    }

    /**
     * Invalidate cached computed properties after a year change or section mutation.
     */
    protected function clearComputedCaches(): void
    {
        $this->clearAcademicYearSelectorCaches();
        $this->clearFilterCaches();

        unset(
            $this->classes,
            $this->filterClasses,
            $this->sections,
            $this->canCreate,
            $this->canManage,
            $this->canViewStaff,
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
     * Resolve a section belonging to the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<Section>
     */
    private function findSchoolSectionOrFail(mixed $sectionId): Section
    {
        $trimmedId = is_string($sectionId) ? trim($sectionId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->with(['academicYear:id,school_id,closed_at', 'schoolClass:id,school_id,name'])
            ->firstOrFail();
    }

    /**
     * Normalize any client-supplied class filter safely to a valid trimmed ULID or empty string.
     */
    private function normalizedClassFilter(): string
    {
        if (! is_string($this->classFilter)) {
            return '';
        }

        $trimmed = trim($this->classFilter);

        return Str::isUlid($trimmed) ? $trimmed : '';
    }
}
