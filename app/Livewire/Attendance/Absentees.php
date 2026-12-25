<?php

namespace App\Livewire\Attendance;

use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\School;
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
 * @property-read bool $hasActiveFilters
 */
class Absentees extends Component
{
    private const int MAX_SEARCH_LENGTH = 100;

    /** Register date (Y-m-d), shared with the Daily tab through the query string. */
    #[Url(except: '')]
    public mixed $date = '';

    #[Url(as: 'student', except: '')]
    public mixed $search = '';

    #[Url(as: 'absence', except: '')]
    public mixed $statusFilter = '';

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
     * Normalize URL-hydrated date, search, and filter values on initial mount.
     */
    public function mount(): void
    {
        $this->date = $this->normalizeDate($this->date);
        $this->search = $this->clampSearch($this->search);
        $this->statusFilter = $this->normalizedStatusFilter()->value ?? '';
        $this->sectionFilter = $this->normalizedSectionFilter() ?? '';
    }

    public function updatedDate(): void
    {
        $this->date = $this->normalizeDate($this->date);
        $this->clearDateCaches();
        $this->sectionFilter = $this->normalizedSectionFilter() ?? '';
    }

    public function updatedSearch(): void
    {
        $this->search = $this->clampSearch($this->search);
        $this->clearFilterCaches();
    }

    public function updatedStatusFilter(): void
    {
        $this->statusFilter = $this->normalizedStatusFilter()->value ?? '';
        $this->clearFilterCaches();
    }

    public function updatedSectionFilter(): void
    {
        $this->sectionFilter = $this->normalizedSectionFilter() ?? '';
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
        $this->sectionFilter = $this->normalizedSectionFilter() ?? '';
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'statusFilter', 'sectionFilter']);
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
     * List the sections offered in the section filter.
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
     * Apply the search, status, and section filters.
     *
     * @return list<AbsenteeRow>
     */
    #[Computed]
    public function filteredAbsentees(): array
    {
        $search = $this->normalizedSearch();
        $status = $this->normalizedStatusFilter();
        $sectionId = $this->normalizedSectionFilter();

        return array_values(array_filter(
            $this->absentees,
            static function (array $row) use ($search, $status, $sectionId): bool {
                if ($status instanceof AttendanceStatus && $row['status'] !== $status) {
                    return false;
                }

                if ($sectionId !== null && $row['section_id'] !== $sectionId) {
                    return false;
                }

                if ($search === '') {
                    return true;
                }

                return str_contains(mb_strtolower($row['student_name']), $search)
                    || ($row['roll_number'] !== null && (string) $row['roll_number'] === $search);
            },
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
        return $this->normalizedSearch() !== ''
            || $this->normalizedStatusFilter() instanceof AttendanceStatus
            || $this->normalizedSectionFilter() !== null;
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

    private function clampSearch(mixed $value): string
    {
        return is_string($value) ? mb_substr($value, 0, self::MAX_SEARCH_LENGTH) : '';
    }

    private function normalizedSearch(): string
    {
        return mb_strtolower(trim($this->clampSearch($this->search)));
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
     * Accept only a section offered in the section filter.
     */
    private function normalizedSectionFilter(): ?string
    {
        $sectionId = is_string($this->sectionFilter) ? trim($this->sectionFilter) : '';

        return $sectionId !== '' && $this->sectionOptions->contains('id', $sectionId) ? $sectionId : null;
    }

    /**
     * Forget filter-dependent computed values after search or filter changes.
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

        $this->clearFilterCaches();
    }
}
