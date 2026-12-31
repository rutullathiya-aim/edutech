<?php

namespace App\Livewire\Attendance;

use App\Enums\AttendanceStatus;
use App\Livewire\Concerns\FiltersByClassAndSection;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Queries\AttendanceOverviewQuery;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Students who were absent, late, on half day, or on leave on a date, with their primary guardian for follow-up.
 *
 * Class teachers see only their own sections. Guardian contacts appear only to users who may view students.
 *
 * @phpstan-import-type DayContext from AttendanceOverviewQuery
 * @phpstan-import-type AbsenteeRow from AttendanceOverviewQuery
 *
 * @property-read School $school
 * @property-read string $todayStr
 * @property-read string $selectedDate
 * @property-read CarbonImmutable $selectedDay
 * @property-read bool $canManage
 * @property-read bool $canViewStudents
 * @property-read DayContext $dayContext
 * @property-read Collection<int, Section> $sectionOptions
 * @property-read list<AbsenteeRow> $absentees
 * @property-read list<AbsenteeRow> $filteredAbsentees
 * @property-read array<string, int> $statusCounts
 * @property-read Collection<int, SchoolClass> $classOptions
 * @property-read Collection<int, Section> $classSectionOptions
 * @property-read bool $showsClassSectionFilters
 * @property-read bool $hasActiveFilters
 */
class Absentees extends Component
{
    use FiltersByClassAndSection;

    /** Register date (Y-m-d), shared with the Daily tab through the query string. */
    #[Url(except: '')]
    public mixed $date = '';

    #[Url(as: 'absence', except: '')]
    public mixed $statusFilter = '';

    #[Url(as: 'class', except: '')]
    public mixed $classFilter = '';

    #[Url(as: 'section', except: '')]
    public mixed $sectionFilter = '';

    /**
     * Re-authorize attendance access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AttendanceSession::class);
    }

    /**
     * Normalize URL-hydrated date and filter values on initial mount.
     */
    public function mount(): void
    {
        $this->date = $this->normalizeDate($this->date);
        $this->statusFilter = $this->normalizedStatusFilter()->value ?? '';
        $this->normalizeClassSectionFilters();
    }

    public function updatedDate(): void
    {
        $this->date = $this->normalizeDate($this->date);
        $this->clearDateCaches();
    }

    public function updatedStatusFilter(): void
    {
        $this->statusFilter = $this->normalizedStatusFilter()->value ?? '';
        $this->clearFilterCaches();
    }

    /**
     * Step one day back or forward, never past today.
     */
    public function shiftDate(mixed $days): void
    {
        if (! in_array($days, [-1, 1], true)) {
            return;
        }

        $this->date = $this->normalizeDate($this->selectedDay->addDays($days)->toDateString());
        $this->clearDateCaches();
    }

    public function resetFilters(): void
    {
        $this->reset(['statusFilter', 'classFilter', 'sectionFilter']);
        $this->clearFilterCaches();
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get today's date in the school's timezone.
     */
    #[Computed]
    public function todayStr(): string
    {
        return $this->school->today()->toDateString();
    }

    /**
     * Get the normalized register date.
     */
    #[Computed]
    public function selectedDate(): string
    {
        return $this->normalizeDate($this->date);
    }

    /**
     * Get the register date as a start-of-day date.
     */
    #[Computed]
    public function selectedDay(): CarbonImmutable
    {
        return IndianDate::parseDatabaseDate($this->selectedDate) ?? $this->school->today();
    }

    /**
     * Determine whether the user manages attendance for every section.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
    }

    /**
     * Determine whether the user may see student profiles and guardian contacts.
     */
    #[Computed]
    public function canViewStudents(): bool
    {
        return auth()->user()?->can('viewAny', Student::class) ?? false;
    }

    /**
     * Resolve the academic year covering the date.
     *
     * @return DayContext
     */
    #[Computed]
    public function dayContext(): array
    {
        return app(AttendanceOverviewQuery::class)->dayContext($this->school, $this->selectedDate);
    }

    /**
     * List the visible sections offered in the class and section filters.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sectionOptions(): Collection
    {
        $academicYear = $this->dayContext['academic_year'];

        if (! $academicYear instanceof AcademicYear) {
            return new Collection;
        }

        return app(AttendanceOverviewQuery::class)->sections($academicYear, $this->classTeacherScope());
    }

    /**
     * Load the date's absentees across the visible sections.
     *
     * @return list<AbsenteeRow>
     */
    #[Computed]
    public function absentees(): array
    {
        $academicYear = $this->dayContext['academic_year'];

        if (! $academicYear instanceof AcademicYear) {
            return [];
        }

        return app(AttendanceOverviewQuery::class)->absentees(
            $this->school,
            $academicYear,
            $this->selectedDate,
            $this->classTeacherScope(),
            $this->canViewStudents,
        );
    }

    /**
     * Apply the status, class, and section filters.
     *
     * @return list<AbsenteeRow>
     */
    #[Computed]
    public function filteredAbsentees(): array
    {
        $status = $this->normalizedStatusFilter();
        $sectionIds = $this->filteredSectionIds();

        return array_values(array_filter(
            $this->absentees,
            static fn (array $row): bool => (! $status instanceof AttendanceStatus || $row['status'] === $status)
                && ($sectionIds === null || isset($sectionIds[$row['section_id']])),
        ));
    }

    /**
     * Count the date's absentees by status, before filters.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function statusCounts(): array
    {
        $counts = [];

        foreach (AttendanceStatus::notPresentCases() as $status) {
            $counts[$status->value] = 0;
        }

        foreach ($this->absentees as $row) {
            $counts[$row['status']->value] = ($counts[$row['status']->value] ?? 0) + 1;
        }

        return $counts;
    }

    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->normalizedStatusFilter() instanceof AttendanceStatus
            || $this->hasClassSectionFilter();
    }

    /**
     * Render the absentees tab.
     */
    public function render(): View
    {
        return view('livewire.attendance.absentees');
    }

    /**
     * Limit rows to the user's own sections unless they manage attendance.
     */
    private function classTeacherScope(): ?string
    {
        if ($this->canManage) {
            return null;
        }

        $userId = auth()->id();

        return is_string($userId) ? $userId : '';
    }

    /**
     * Keep a valid Y-m-d date no later than today, otherwise use today.
     */
    private function normalizeDate(mixed $value): string
    {
        $today = $this->todayStr;
        $parsed = IndianDate::parseDatabaseDate(is_string($value) ? $value : null);

        return $parsed instanceof CarbonImmutable ? min($parsed->toDateString(), $today) : $today;
    }

    /**
     * Accept only the statuses that appear on this list.
     */
    private function normalizedStatusFilter(): ?AttendanceStatus
    {
        $status = is_string($this->statusFilter) ? AttendanceStatus::tryFrom(trim($this->statusFilter)) : null;

        return $status instanceof AttendanceStatus && $status !== AttendanceStatus::Present ? $status : null;
    }

    /**
     * List the visible sections for the class and section filters.
     *
     * @return Collection<int, Section>
     */
    protected function filterableSections(): Collection
    {
        return $this->sectionOptions;
    }

    /**
     * Forget filter-dependent computed values after a filter changes.
     */
    private function clearFilterCaches(): void
    {
        unset($this->filteredAbsentees, $this->hasActiveFilters);
    }

    /**
     * Forget every date-dependent computed value after the date changes.
     */
    private function clearDateCaches(): void
    {
        unset(
            $this->selectedDate,
            $this->selectedDay,
            $this->dayContext,
            $this->sectionOptions,
            $this->absentees,
            $this->statusCounts,
        );

        $this->normalizeClassSectionFilters();
        $this->clearFilterCaches();
    }
}
