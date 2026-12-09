<?php

namespace App\Livewire\Students;

use App\Enums\StudentStatus;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Support\LikePattern;
use App\Support\MobileNumber;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @property-read School $school
 * @property-read bool $canManage
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read Collection<int, SchoolClass> $classes
 * @property-read Collection<int, Section> $sections
 * @property-read LengthAwarePaginator<int, Student> $students
 */
#[Title('Students')]
class Index extends Component
{
    use InteractsWithStudentScreens, WithPagination;

    public string $academic_year_id = '';

    public string $class_id = '';

    public string $section_id = '';

    public string $status = '';

    public string $search = '';

    /**
     * Re-authorize students directory access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Student::class);
    }

    /**
     * Default academic year filter on first mount.
     */
    public function mount(): void
    {
        $years = $this->academicYears;
        $defaultYear = $years->firstWhere('is_current', true) ?? $years->first();

        $this->academic_year_id = $defaultYear !== null ? $defaultYear->id : '';
    }

    /**
     * Reset dependent section filter and pagination when the academic year changes.
     */
    public function updatedAcademicYearId(): void
    {
        $this->section_id = '';
        $this->resetPage();
        $this->clearComputedCaches();
    }

    /**
     * Reset dependent section filter and pagination when the class changes.
     */
    public function updatedClassId(): void
    {
        $this->section_id = '';
        $this->resetPage();
        $this->clearComputedCaches();
    }

    /**
     * Reset pagination when section filter changes.
     */
    public function updatedSectionId(): void
    {
        $this->resetPage();
        unset($this->students);
    }

    /**
     * Reset pagination when status filter changes.
     */
    public function updatedStatus(): void
    {
        $this->resetPage();
        unset($this->students);
    }

    /**
     * Reset pagination when search query changes.
     */
    public function updatedSearch(): void
    {
        $this->resetPage();
        unset($this->students);
    }

    /**
     * Determine whether the signed-in user may admit or edit students.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('create', Student::class) ?? false;
    }

    /**
     * Get all classes in this school for the filter dropdown.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function classes(): Collection
    {
        return SchoolClass::query()
            ->ordered()
            ->get();
    }

    /**
     * Get sections filtered by selected academic year and optional class.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        if ($this->academic_year_id === '' || ! Str::isUlid($this->academic_year_id)) {
            return new Collection;
        }

        $classFilter = $this->class_id !== '' && Str::isUlid($this->class_id) ? $this->class_id : null;

        return Section::query()
            ->where('academic_year_id', $this->academic_year_id)
            ->when($classFilter !== null, fn (Builder $query) => $query->where('class_id', $classFilter))
            ->with('schoolClass:id,school_id,name,sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Load paginated non-sensitive student rows with constant query count regardless of student volume.
     *
     * @return LengthAwarePaginator<int, Student>
     */
    #[Computed]
    public function students(): LengthAwarePaginator
    {
        $like = LikePattern::escaped($this->search);
        $mobileLike = $this->resolveMobileLikePattern();
        $yearFilter = $this->academic_year_id !== '' && Str::isUlid($this->academic_year_id) ? $this->academic_year_id : null;
        $classFilter = $this->class_id !== '' && Str::isUlid($this->class_id) ? $this->class_id : null;
        $sectionFilter = $this->section_id !== '' && Str::isUlid($this->section_id) ? $this->section_id : null;

        return Student::query()
            ->select([
                'students.id',
                'students.school_id',
                'students.admission_no',
                'students.admission_date',
                'students.name',
                'students.gender',
                'students.status',
            ])
            ->when(
                $yearFilter !== null || $classFilter !== null || $sectionFilter !== null,
                function (Builder $query) use ($yearFilter, $classFilter, $sectionFilter): void {
                    $query->whereHas('enrollments', function (Builder $enrollmentQuery) use ($yearFilter, $classFilter, $sectionFilter): void {
                        if ($yearFilter !== null) {
                            $enrollmentQuery->where('academic_year_id', $yearFilter);
                        }

                        if ($sectionFilter !== null) {
                            $enrollmentQuery->where('section_id', $sectionFilter);
                        } elseif ($classFilter !== null) {
                            $enrollmentQuery->whereHas('section', function (Builder $sectionQuery) use ($classFilter): void {
                                $sectionQuery->where('class_id', $classFilter);
                            });
                        }
                    });
                },
            )
            ->when(
                $this->status !== '' && StudentStatus::tryFrom($this->status) !== null,
                fn (Builder $query) => $query->where('students.status', $this->status),
            )
            ->when($like !== null || $mobileLike !== null, function (Builder $query) use ($like, $mobileLike): void {
                $query->where(static function (Builder $searchQuery) use ($like, $mobileLike): void {
                    if ($like !== null) {
                        $searchQuery->whereRaw("students.name LIKE ? ESCAPE '!'", [$like])
                            ->orWhereRaw("students.admission_no LIKE ? ESCAPE '!'", [$like]);
                    }

                    if ($mobileLike !== null) {
                        $method = $like !== null ? 'orWhereHas' : 'whereHas';
                        $searchQuery->{$method}('guardians', static function (Builder $guardianQuery) use ($mobileLike): void {
                            $guardianQuery->whereRaw("guardians.mobile LIKE ? ESCAPE '!'", [$mobileLike]);
                        });
                    }
                });
            })
            ->with([
                'enrollments' => static function ($query) use ($yearFilter): void {
                    if ($yearFilter !== null) {
                        $query->where('academic_year_id', $yearFilter);
                    }

                    $query->with([
                        'academicYear:id,school_id,is_current,starts_on',
                        'section:id,school_id,class_id,academic_year_id,name',
                        'section.schoolClass:id,school_id,name,sort_order',
                    ]);
                },
                'studentGuardians' => static function ($query): void {
                    $query->where('is_primary', true)
                        ->with('guardian:id,school_id,name,mobile');
                },
            ])
            ->orderBy('students.name')
            ->orderBy('students.id')
            ->paginate(25);
    }

    /**
     * Render the students list view.
     */
    public function render(): View
    {
        return view('livewire.students.index');
    }

    /**
     * Normalize user mobile search input before escaping for LIKE lookup on guardians.mobile.
     */
    private function resolveMobileLikePattern(): ?string
    {
        $trimmed = trim($this->search);

        if ($trimmed === '') {
            return null;
        }

        $normalized = MobileNumber::normalize($trimmed);

        if ($normalized !== null && MobileNumber::isValid($normalized)) {
            return LikePattern::escaped($normalized);
        }

        $digits = preg_replace('/\D+/', '', $trimmed);

        if (is_string($digits) && strlen($digits) >= 4) {
            return LikePattern::escaped($digits);
        }

        return null;
    }

    /**
     * Clear memoized filter and directory caches.
     */
    private function clearComputedCaches(): void
    {
        unset($this->sections, $this->students);
    }
}
