<?php

namespace App\Livewire\Setup;

use App\Actions\Attendance\AssignClassTeacher;
use App\Enums\SchoolRole;
use App\Livewire\Setup\Concerns\InteractsWithSectionModal;
use App\Models\AcademicYear;
use App\Models\Membership;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Manage class sections grouped in a filterable table for each academic year.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 * @property-read Collection<int, SchoolClass> $classes
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Collection<int, SchoolClass> $filterClasses
 * @property-read Collection<int, Section> $sections
 * @property-read Collection<int, Section> $filteredSections
 * @property-read bool $hasActiveFilters
 * @property-read array{total_count: int, assigned_count: int, total_capacity: int} $stats
 * @property-read bool $canCreate
 * @property-read bool $canDelete
 * @property-read bool $canManage
 * @property-read bool $canActOnRows
 * @property-read bool $canAssignClassTeacher
 * @property-read Collection<int, Membership> $activeClassTeacherCandidates
 * @property-read list<string> $activeClassTeacherUserIds
 * @property-read array<string, string|null> $activeClassTeacherRoleLabels
 */
class Sections extends Component
{
    use InteractsWithSectionModal;

    private const int MAX_SEARCH_LENGTH = 100;

    #[Locked]
    public int $teacherSelectVersion = 0;

    public string $academic_year_id = '';

    public mixed $search = '';

    public mixed $classFilter = '';

    private bool $selectedAcademicYearLoaded = false;

    private ?AcademicYear $resolvedSelectedAcademicYear = null;

    /**
     * Re-verify section-view permission on mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Section::class);
    }

    /**
     * Select the current or most recent academic year by default.
     */
    public function mount(): void
    {
        $defaultYear = $this->academicYears->firstWhere('is_current', true)
            ?? $this->academicYears->first();

        $this->academic_year_id = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';
    }

    /**
     * Clear cached computed state and stale errors when switching academic years.
     */
    public function updatedAcademicYearId(): void
    {
        $this->resetValidation();
        $this->clearComputedCaches();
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
        if (! is_string($this->classFilter)) {
            $this->classFilter = '';
        }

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
     * Assign or unassign a class teacher for the given section using AssignClassTeacher.
     */
    public function assignClassTeacher(mixed $sectionId, mixed $teacherUserId, AssignClassTeacher $assignClassTeacher): void
    {
        $section = $this->findSchoolSectionOrFail($sectionId);
        $this->authorize('assignClassTeacher', $section);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (! is_string($teacherUserId)) {
            $this->teacherSelectVersion++;

            throw ValidationException::withMessages([
                'class_teacher_user_id' => __('The selected user must have an active staff membership in this school.'),
            ]);
        }

        $trimmedTeacherId = trim($teacherUserId);
        $teacher = null;

        if ($trimmedTeacherId !== '') {
            if (! Str::isUlid($trimmedTeacherId)) {
                $this->teacherSelectVersion++;

                throw ValidationException::withMessages([
                    'class_teacher_user_id' => __('The selected user must have an active staff membership in this school.'),
                ]);
            }

            $membership = Membership::query()
                ->where('school_id', CurrentSchool::idOrFail())
                ->where('user_id', $trimmedTeacherId)
                ->with('user')
                ->first();

            if (! $membership instanceof Membership) {
                $this->teacherSelectVersion++;

                throw ValidationException::withMessages([
                    'class_teacher_user_id' => __('The selected user must have an active staff membership in this school.'),
                ]);
            }

            $teacher = $membership->user;
        }

        try {
            $assignClassTeacher->handle($actor, $section, $teacher);
        } finally {
            $this->teacherSelectVersion++;
            $this->clearComputedCaches();
        }

        Flux::toast(
            variant: 'success',
            text: $teacher instanceof User ? __('Class teacher assigned.') : __('Class teacher unassigned.'),
        );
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
            ->select(['id', 'school_id', 'name', 'starts_on', 'is_current', 'closed_at'])
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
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
     * Determine whether the selected academic year is closed (read-only).
     */
    #[Computed]
    public function isSelectedYearClosed(): bool
    {
        return $this->selectedAcademicYear?->isClosed() ?? false;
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
     * Get active classes available when creating or editing a section.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function activeClasses(): Collection
    {
        return $this->classes
            ->filter(static fn (SchoolClass $schoolClass): bool => $schoolClass->isActive())
            ->values();
    }

    /**
     * Get classes relevant to the toolbar filter (all active classes plus any inactive class with sections in this year).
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
     * Load all sections for the selected academic year ordered by class sort order then section name.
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
            ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'name', 'capacity', 'room', 'class_teacher_user_id', 'updated_at'])
            ->where('academic_year_id', $selectedYear->id)
            ->with([
                'schoolClass:id,name,sort_order,status',
                'classTeacher:id,name',
            ])
            ->orderBy('name')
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
     * Compute summary statistics for the selected academic year's sections without extra queries.
     *
     * @return array{total_count: int, assigned_count: int, total_capacity: int}
     */
    #[Computed]
    public function stats(): array
    {
        $sections = $this->sections;
        $assignedCount = 0;
        $totalCapacity = 0;

        foreach ($sections as $section) {
            if ($section->class_teacher_user_id !== null) {
                $assignedCount++;
            }

            if ($section->capacity !== null) {
                $totalCapacity += $section->capacity;
            }
        }

        return [
            'total_count' => $sections->count(),
            'assigned_count' => $assignedCount,
            'total_capacity' => $totalCapacity,
        ];
    }

    /**
     * Determine whether the current user can create new sections.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Section::class) ?? false;
    }

    /**
     * Determine whether the current user can delete sections in this school.
     */
    #[Computed]
    public function canDelete(): bool
    {
        return auth()->user()?->can('delete', Section::class) ?? false;
    }

    /**
     * Determine whether the current user can create or update sections in this school.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate || $this->canUpdateInCollection($this->sections);
    }

    /**
     * Determine whether any listed section row exposes edit or delete controls for the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($this->filteredSections as $section) {
            if ($user->can('update', $section) || $user->can('delete', $section)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the current user can assign or unassign class teachers.
     */
    #[Computed]
    public function canAssignClassTeacher(): bool
    {
        return auth()->user()?->can('assignClassTeacher', Section::class) ?? false;
    }

    /**
     * Load active staff members eligible to serve as class teachers in the current school.
     *
     * @return Collection<int, Membership>
     */
    #[Computed]
    public function activeClassTeacherCandidates(): Collection
    {
        $schoolId = CurrentSchool::idOrFail();

        return Membership::query()
            ->where('school_id', $schoolId)
            ->active()
            ->withSchoolRole(SchoolRole::staffCases(), $schoolId)
            ->with(['user:id,name', 'user.roles'])
            ->get()
            ->sortBy(static function (Membership $membership): string {
                $role = $membership->staffRole();
                $priority = $role === SchoolRole::Teacher ? '0' : '1';
                $name = strtolower($membership->user->name ?? '');

                return "{$priority}|{$name}";
            })
            ->values();
    }

    /**
     * Get the user IDs of staff members who currently hold an active membership in the current school.
     *
     * @return list<string>
     */
    #[Computed]
    public function activeClassTeacherUserIds(): array
    {
        $ids = [];

        foreach ($this->activeClassTeacherCandidates as $candidate) {
            $ids[] = $candidate->user_id;
        }

        return $ids;
    }

    /**
     * Map candidate user IDs to their resolved school role value for fast dropdown rendering.
     *
     * @return array<string, string|null>
     */
    #[Computed]
    public function activeClassTeacherRoleLabels(): array
    {
        $labels = [];

        foreach ($this->activeClassTeacherCandidates as $candidate) {
            $labels[$candidate->user_id] = $candidate->staffRole()?->value;
        }

        return $labels;
    }

    /**
     * Render the sections setup page.
     */
    public function render(): View
    {
        return view('livewire.setup.sections');
    }

    /**
     * Invalidate only filter-dependent computed caches when search or class filter state changes.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->filteredSections,
            $this->hasActiveFilters,
            $this->canActOnRows,
        );
    }

    /**
     * Invalidate cached computed properties after year change or section mutation.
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
            $this->classes,
            $this->activeClasses,
            $this->filterClasses,
            $this->sections,
            $this->stats,
            $this->canCreate,
            $this->canDelete,
            $this->canManage,
            $this->activeClassTeacherCandidates,
            $this->activeClassTeacherUserIds,
            $this->activeClassTeacherRoleLabels,
        );
    }

    /**
     * Determine whether the current user can update sections in the given collection.
     *
     * @param  Collection<int, Section>  $sections
     */
    private function canUpdateInCollection(Collection $sections): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($sections as $section) {
            if ($user->can('update', $section)) {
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
