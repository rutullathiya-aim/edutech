<?php

namespace App\Livewire\Attendance\DailyAttendance;

use App\Enums\AttendanceRegisterFilter;
use App\Livewire\Concerns\FiltersByClassAndSection;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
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
 * One day's registers for every section the user can see, with class, section, and register filters, and per-section actions.
 *
 * Class teachers see only their own sections. They can open past days read-only.
 *
 * @phpstan-import-type DayContext from AttendanceOverviewQuery
 * @phpstan-import-type SectionRow from AttendanceOverviewQuery
 *
 * @property-read School $school
 * @property-read string $todayStr
 * @property-read string $selectedDate
 * @property-read CarbonImmutable $selectedDay
 * @property-read bool $canManage
 * @property-read array<string, string> $staffProfileMembershipIds
 * @property-read DayContext $dayContext
 * @property-read list<SectionRow> $sectionRows
 * @property-read list<SectionRow> $filteredRows
 * @property-read bool $canMarkOnDate
 * @property-read list<array{value: string, label: string}> $filterRegisterOptions
 * @property-read Collection<int, SchoolClass> $classOptions
 * @property-read Collection<int, Section> $classSectionOptions
 * @property-read bool $showsClassSectionFilters
 * @property-read bool $hasActiveFilters
 */
class Index extends Component
{
    use FiltersByClassAndSection;

    /** Register date (Y-m-d), kept in the query string. */
    #[Url(except: '')]
    public mixed $date = '';

    #[Url(as: 'class', except: '')]
    public mixed $classFilter = '';

    #[Url(as: 'section', except: '')]
    public mixed $sectionFilter = '';

    #[Url(as: 'status', except: '')]
    public mixed $registerFilter = '';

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
        $this->normalizeClassSectionFilters();
        $this->registerFilter = AttendanceRegisterFilter::resolve($this->registerFilter)->value ?? '';
    }

    /**
     * Keep a valid date no later than today and re-read that day's registers.
     */
    public function updatedDate(): void
    {
        $this->date = $this->normalizeDate($this->date);
        $this->clearDateCaches();
    }

    /**
     * Keep only a valid register filter and re-filter the rows.
     */
    public function updatedRegisterFilter(): void
    {
        $this->registerFilter = AttendanceRegisterFilter::resolve($this->registerFilter)->value ?? '';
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

    /**
     * Jump back to today's registers.
     */
    public function showToday(): void
    {
        $this->date = $this->todayStr;
        $this->clearDateCaches();
    }

    /**
     * Clear the class, section, and register filters.
     */
    public function resetFilters(): void
    {
        $this->reset(['classFilter', 'sectionFilter', 'registerFilter']);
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
     * Map each listed staff member's user ID to the membership ID of their staff profile, for profile links.
     *
     * Covers the class teachers and whoever took or last edited a listed register. Empty when the user may not view staff.
     * Uses one query.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function staffProfileMembershipIds(): array
    {
        if (! (auth()->user()?->can('viewAny', Membership::class) ?? false)) {
            return [];
        }

        $userIds = [];

        foreach ($this->sectionRows as $row) {
            $userIds[] = $row['section']->class_teacher_user_id;
            $userIds[] = $row['session']?->taken_by;
            $userIds[] = $row['session']?->updated_by;
        }

        $userIds = array_values(array_unique(array_filter($userIds, static fn (?string $userId): bool => $userId !== null)));

        return app(AttendanceOverviewQuery::class)->staffProfileMembershipIds($this->school->id, $userIds);
    }

    /**
     * Determine whether the user manages attendance for every section and date.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
    }

    /**
     * Resolve the academic year covering the date and whether the date is a holiday or weekly off.
     *
     * @return DayContext
     */
    #[Computed]
    public function dayContext(): array
    {
        return app(AttendanceOverviewQuery::class)->dayContext($this->school, $this->selectedDate);
    }

    /**
     * Load the date's register state for each visible section.
     *
     * @return list<SectionRow>
     */
    #[Computed]
    public function sectionRows(): array
    {
        $academicYear = $this->dayContext['academic_year'];

        if (! $academicYear instanceof AcademicYear) {
            return [];
        }

        return app(AttendanceOverviewQuery::class)->sectionRows(
            $this->school,
            $academicYear,
            $this->selectedDate,
            $this->classTeacherScope(),
        );
    }

    /**
     * Apply the class, section, and register filters to the section rows.
     *
     * @return list<SectionRow>
     */
    #[Computed]
    public function filteredRows(): array
    {
        $sectionIds = $this->filteredSectionIds();
        $filter = AttendanceRegisterFilter::resolve($this->registerFilter);

        return array_values(array_filter(
            $this->sectionRows,
            static function (array $row) use ($sectionIds, $filter): bool {
                if ($sectionIds !== null && ! isset($sectionIds[$row['section']->id])) {
                    return false;
                }

                $hasSession = $row['session'] instanceof AttendanceSession;

                return match ($filter) {
                    AttendanceRegisterFilter::NotMarked => ! $hasSession && $row['student_count'] > 0 && $row['non_working_reason'] === null,
                    AttendanceRegisterFilter::Marked => $hasSession,
                    null => true,
                };
            },
        ));
    }

    /**
     * Get the register filter options available for the table filter dropdown.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function filterRegisterOptions(): array
    {
        return AttendanceRegisterFilter::options();
    }

    /**
     * Determine once whether the user may mark registers on this date, before per-section day rules.
     *
     * Mirrors AttendanceSessionPolicy::mark() without a policy call per row. The Take attendance page re-checks the full policy.
     */
    #[Computed]
    public function canMarkOnDate(): bool
    {
        $academicYear = $this->dayContext['academic_year'];

        return (auth()->user()?->can('markAny', AttendanceSession::class) ?? false)
            && $academicYear instanceof AcademicYear
            && ! $academicYear->isClosed()
            && $this->selectedDate <= $this->todayStr
            && ($this->canManage || $this->selectedDate >= $this->school->today()->subDays($this->school->attendanceEditWindowDays())->toDateString());
    }

    /**
     * Determine whether a class, section, or register filter is narrowing the list.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->hasClassSectionFilter()
            || AttendanceRegisterFilter::resolve($this->registerFilter) instanceof AttendanceRegisterFilter;
    }

    /**
     * Render the daily registers tab.
     */
    public function render(): View
    {
        return view('livewire.attendance.daily-attendance.index');
    }

    /**
     * List the visible sections for the class and section filters.
     *
     * @return Collection<int, Section>
     */
    protected function filterableSections(): Collection
    {
        return new Collection(array_column($this->sectionRows, 'section'));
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
     * Forget filter-dependent computed values after a filter changes.
     */
    private function clearFilterCaches(): void
    {
        unset($this->filteredRows, $this->hasActiveFilters);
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
            $this->sectionRows,
            $this->staffProfileMembershipIds,
            $this->canMarkOnDate,
        );

        $this->normalizeClassSectionFilters();
        $this->clearFilterCaches();
    }
}
