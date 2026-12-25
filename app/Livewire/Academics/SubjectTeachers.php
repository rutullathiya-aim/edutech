<?php

namespace App\Livewire\Academics;

use App\Livewire\Academics\Concerns\InteractsWithAcademicsTableFilters;
use App\Livewire\Academics\Concerns\InteractsWithAcademicYearSelector;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List one academic year's sections with how many subjects have a teacher; the embedded modal edits one section.
 *
 * @property-read Collection<int, Section> $sections
 * @property-read Collection<int, Section> $filteredSections
 * @property-read Collection<int, SchoolClass> $filterClasses
 * @property-read int $activeSubjectCount
 * @property-read bool $hasActiveFilters
 * @property-read bool $canManage
 */
class SubjectTeachers extends Component
{
    use InteractsWithAcademicsTableFilters, InteractsWithAcademicYearSelector;

    public mixed $search = '';

    public mixed $classFilter = '';

    /**
     * Re-verify permission to see subject teachers on mount and every subsequent Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', TeachingAssignment::class);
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
     * Clear search and class filters while keeping the selected academic year.
     */
    public function resetFilters(): void
    {
        $this->reset(['search', 'classFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Re-read the table after the modal saved, or found the section changed elsewhere.
     */
    #[On(SubjectTeachersModal::CHANGED_EVENT)]
    public function refreshSections(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Load the selected year's sections with their class teacher and subject teachers, in class order.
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
            ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'name', 'class_teacher_user_id'])
            ->where('academic_year_id', $selectedYear->id)
            ->with([
                'schoolClass:id,name,sort_order,status',
                'classTeacher:id,name',
                'teachingAssignments' => static fn ($query) => $query
                    ->select(['id', 'school_id', 'section_id', 'subject_id', 'teacher_user_id'])
                    ->with(['subject:id,name,status', 'teacher:id,name']),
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
     * Filter the sections by search text (class, section, or any teacher's name) and by class.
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

                if ($trimmedSearch === '') {
                    return true;
                }

                $searchable = [
                    $section->name,
                    $section->schoolClass->name,
                    $section->classTeacher->name ?? '',
                    ...$section->teachingAssignments->map(static fn (TeachingAssignment $assignment): string => $assignment->teacher->name ?? '')->all(),
                ];

                foreach ($searchable as $value) {
                    if (str_contains(mb_strtolower($value), $trimmedSearch)) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    /**
     * Get the classes offered by the class filter: those with a section in the selected year.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function filterClasses(): Collection
    {
        return new Collection($this->sections
            ->map(static fn (Section $section): SchoolClass => $section->schoolClass)
            ->unique('id')
            ->values()
            ->all());
    }

    /**
     * Count the subjects a section can have a teacher for, which is every active subject.
     */
    #[Computed]
    public function activeSubjectCount(): int
    {
        return Subject::query()->active()->count();
    }

    /**
     * Determine whether any search text or class filter is applied.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedSearch() !== '' || $this->normalizedClassFilter() !== '';
    }

    /**
     * Determine whether the current user may change subject teachers at all.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', TeachingAssignment::class) ?? false;
    }

    /**
     * Render the subject teachers tab panel.
     */
    public function render(): View
    {
        return view('livewire.academics.subject-teachers');
    }

    /**
     * Invalidate only filter-dependent computed caches when the search or class filter changes.
     */
    private function clearFilterCaches(): void
    {
        unset($this->filteredSections, $this->hasActiveFilters);
    }

    /**
     * Invalidate cached computed properties after a year change or a save.
     */
    protected function clearComputedCaches(): void
    {
        $this->clearAcademicYearSelectorCaches();
        $this->clearFilterCaches();

        unset($this->sections, $this->filterClasses, $this->activeSubjectCount, $this->canManage);
    }

    /**
     * Normalize any client-supplied class filter to a trimmed ULID or an empty string.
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
