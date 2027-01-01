<?php

namespace App\Livewire\Students;

use App\Livewire\Concerns\InteractsWithTableSearch;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Queries\StudentDirectoryQuery;
use App\Support\TablePageSize;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canCreate
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read Collection<int, SchoolClass> $classes
 * @property-read Collection<int, Section> $sections
 * @property-read bool $hasSearchFilter
 * @property-read bool $hasActiveFilters
 * @property-read array{total_count: int, active_count: int, passed_out_count: int, left_count: int} $stats
 * @property-read LengthAwarePaginator<int, Student> $students
 * @property-read bool $canEditAnyStudent
 */
#[Title('Students')]
class Index extends Component
{
    use InteractsWithStudentScreens, InteractsWithTableSearch, WithPagination;

    private const int PER_PAGE = 25;

    /** Key the user's rows-per-page choice for this table is saved under. */
    private const string PAGE_SIZE_KEY = 'students';

    /** Year filter value that lists students from every academic year. */
    public const string ALL_YEARS = 'all';

    /** Academic year ULID, ALL_YEARS, or '' until mount applies the default year. */
    #[Url(as: 'year', except: '')]
    public mixed $academic_year_id = '';

    #[Url(as: 'class', except: '')]
    public mixed $class_id = '';

    #[Url(as: 'section', except: '')]
    public mixed $section_id = '';

    #[Url(except: '')]
    public mixed $search = '';

    /** Rows shown per page, one of TablePageSize::OPTIONS. */
    #[Url(except: self::PER_PAGE)]
    public mixed $perPage = self::PER_PAGE;

    /**
     * Re-authorize students directory access on every Livewire request.
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Student::class);
    }

    /**
     * Normalize filters copied from the URL, defaulting the year filter to the current academic year.
     */
    public function mount(): void
    {
        $this->academic_year_id = $this->normalizedYearFilter();
        $this->class_id = $this->normalizedUlid($this->class_id) ?? '';
        $this->section_id = $this->normalizedUlid($this->section_id) ?? '';
        $this->search = $this->clampSearch($this->search);
        $this->perPage = TablePageSize::initial($this->perPage, self::PAGE_SIZE_KEY, self::PER_PAGE);
        $this->showLastPageWhenCurrentPageIsEmpty();
    }

    /**
     * Normalize year filter, clear dependent section filter, and reset pagination.
     */
    public function updatedAcademicYearId(): void
    {
        $this->academic_year_id = $this->normalizedYearFilter();
        $this->section_id = '';
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Normalize class filter, clear dependent section filter, and reset pagination.
     */
    public function updatedClassId(): void
    {
        $this->class_id = $this->normalizedUlid($this->class_id) ?? '';
        $this->section_id = '';
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Normalize section filter and reset pagination.
     */
    public function updatedSectionId(): void
    {
        $this->section_id = $this->normalizedUlid($this->section_id) ?? '';
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Normalize search query, clamp length, and reset pagination.
     */
    public function updatedSearch(): void
    {
        $this->search = $this->clampSearch($this->search);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Keep only an offered page size and go back to the first page.
     */
    public function updatedPerPage(): void
    {
        $this->perPage = TablePageSize::choose($this->perPage, self::PAGE_SIZE_KEY, self::PER_PAGE);
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Clear active search/class/section filters and restore the default academic year filter.
     */
    public function resetFilters(): void
    {
        $this->reset(['class_id', 'section_id', 'search']);
        $this->academic_year_id = $this->defaultAcademicYearId();
        $this->resetPage();
        $this->clearFilterCaches();
    }

    /**
     * Resolve the current academic year from the loaded school years list without an extra query.
     */
    #[Computed]
    public function currentAcademicYear(): ?AcademicYear
    {
        return $this->academicYears->firstWhere('is_current', true);
    }

    /**
     * Determine whether the signed-in user may admit or edit students.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Student::class) ?? false;
    }

    /**
     * Get all classes in this school for the filter dropdown with minimal columns.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function classes(): Collection
    {
        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'sort_order'])
            ->ordered()
            ->get();
    }

    /**
     * Get sections filtered by selected academic year and optional class with minimal columns.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        $yearId = $this->normalizedUlid($this->academic_year_id);

        if ($yearId === null) {
            return new Collection;
        }

        $classId = $this->normalizedUlid($this->class_id);

        return Section::query()
            ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'name'])
            ->where('academic_year_id', $yearId)
            ->when($classId !== null, static fn (Builder $query) => $query->where('class_id', $classId))
            ->with('schoolClass:id,school_id,name,sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Determine whether a search query is currently entered.
     */
    #[Computed]
    public function hasSearchFilter(): bool
    {
        return $this->normalizedSearch() !== '';
    }

    /**
     * Determine whether any table search or non-default filter is active.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->hasSearchFilter
            || $this->normalizedUlid($this->class_id) !== null
            || $this->normalizedUlid($this->section_id) !== null
            || $this->academic_year_id !== $this->defaultAcademicYearId();
    }

    /**
     * Compute student directory summary counts via lightweight SQL aggregates.
     *
     * @return array{total_count: int, active_count: int, passed_out_count: int, left_count: int}
     */
    #[Computed]
    public function stats(): array
    {
        return app(StudentDirectoryQuery::class)->stats($this->school->id);
    }

    /**
     * Load SQL-paginated non-sensitive student rows for the current page with constant query count.
     *
     * @return LengthAwarePaginator<int, Student>
     */
    #[Computed]
    public function students(): LengthAwarePaginator
    {
        return app(StudentDirectoryQuery::class)->paginate(
            schoolId: $this->school->id,
            search: $this->clampSearch($this->search),
            academicYearId: $this->normalizedUlid($this->academic_year_id),
            classId: $this->normalizedUlid($this->class_id),
            sectionId: $this->normalizedUlid($this->section_id),
            page: (int) $this->getPage(),
            perPage: TablePageSize::normalize($this->perPage, self::PER_PAGE),
        );
    }

    /**
     * Render the students directory view.
     */
    /**
     * Whether the user can edit at least one student on this page, which decides if the Actions column is shown.
     */
    #[Computed]
    public function canEditAnyStudent(): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        return collect($this->students->items())->contains(
            static fn (Student $student): bool => $user->can('update', $student),
        );
    }

    public function render(): View
    {
        return view('livewire.students.index');
    }

    /**
     * Invalidate filter-dependent computed caches when search or filter state changes.
     */
    protected function clearFilterCaches(): void
    {
        unset(
            $this->sections,
            $this->students,
            $this->canEditAnyStudent,
            $this->hasSearchFilter,
            $this->hasActiveFilters,
        );
    }

    /**
     * Move to the last page when the current page has no rows, e.g. after a URL page beyond the filtered results.
     */
    private function showLastPageWhenCurrentPageIsEmpty(): void
    {
        $students = $this->students;

        if ($students->isEmpty() && $students->currentPage() > 1) {
            $this->setPage($students->lastPage());
            $this->clearFilterCaches();
        }
    }

    /**
     * Resolve the year filter to ALL_YEARS or a school year ULID, falling back to the default year for anything else.
     */
    private function normalizedYearFilter(): string
    {
        if ($this->academic_year_id === self::ALL_YEARS) {
            return self::ALL_YEARS;
        }

        $yearId = $this->normalizedUlid($this->academic_year_id);

        return $yearId !== null && $this->academicYears->contains('id', $yearId)
            ? $yearId
            : $this->defaultAcademicYearId();
    }

    /**
     * Normalize a potential ULID string filter value safely or return null when empty/invalid.
     */
    private function normalizedUlid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' && Str::isUlid($trimmed) ? $trimmed : null;
    }

    /**
     * Determine the default academic year ID (current year first, otherwise most recent year).
     */
    private function defaultAcademicYearId(): string
    {
        $years = $this->academicYears;
        $defaultYear = $years->firstWhere('is_current', true) ?? $years->first();

        return $defaultYear !== null ? $defaultYear->id : '';
    }
}
