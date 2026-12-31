<?php

namespace App\Livewire\Attendance;

use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\School;
use App\Models\Student;
use App\Queries\AttendanceReportQuery;
use App\Queries\SchoolCalendarQuery;
use App\Support\IndianDate;
use App\Support\SchoolCalendar;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Attendance over a date range: each section's totals and the students below the minimum attendance.
 *
 * Class teachers see only their own sections. Guardian contacts appear only to users who may view students.
 *
 * @phpstan-import-type ReportRange from AttendanceReportQuery
 * @phpstan-import-type SectionReportRow from AttendanceReportQuery
 * @phpstan-import-type StudentReportRow from AttendanceReportQuery
 *
 * @property-read School $school
 * @property-read string $todayStr
 * @property-read bool $canManage
 * @property-read bool $canViewStudents
 * @property-read array{start: string, end: string} $requestedRange
 * @property-read ReportRange $range
 * @property-read int $workingDays
 * @property-read list<SectionReportRow> $sectionRows
 * @property-read list<StudentReportRow> $studentsBelowThreshold
 */
class Reports extends Component
{
    public const string PRESET_THIS_MONTH = 'this_month';

    public const string PRESET_LAST_MONTH = 'last_month';

    public const string PRESET_YEAR_TO_DATE = 'year_to_date';

    #[Url(as: 'from', except: '')]
    public mixed $rangeStart = '';

    #[Url(as: 'to', except: '')]
    public mixed $rangeEnd = '';

    /** The school calendar for the selected range, loaded once per request. */
    private ?SchoolCalendar $resolvedCalendar = null;

    /**
     * Re-authorize attendance access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AttendanceSession::class);
    }

    /**
     * Normalize the URL-hydrated range on initial mount.
     */
    public function mount(): void
    {
        $this->applyRequestedRange();
    }

    public function updatedRangeStart(): void
    {
        $this->applyRequestedRange();
        $this->clearRangeCaches();
    }

    public function updatedRangeEnd(): void
    {
        $this->applyRequestedRange();
        $this->clearRangeCaches();
    }

    /**
     * Select a common range: this month, last month, or the academic year so far.
     */
    public function applyPreset(mixed $preset): void
    {
        $today = $this->school->today();

        [$start, $end] = match ($preset) {
            self::PRESET_THIS_MONTH => [$today->startOfMonth()->toDateString(), $today->toDateString()],
            self::PRESET_LAST_MONTH => [
                $today->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $today->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            self::PRESET_YEAR_TO_DATE => [$this->currentYearStart() ?? $today->startOfMonth()->toDateString(), $today->toDateString()],
            default => [null, null],
        };

        if ($start === null || $end === null) {
            return;
        }

        $this->rangeStart = $start;
        $this->rangeEnd = $end;
        $this->applyRequestedRange();
        $this->clearRangeCaches();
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
     * Get the normalized requested range: valid dates, start not after end, and end not after today.
     *
     * @return array{start: string, end: string}
     */
    #[Computed]
    public function requestedRange(): array
    {
        return $this->normalizedRange();
    }

    /**
     * Clamp the requested range to the academic year it overlaps.
     *
     * @return ReportRange
     */
    #[Computed]
    public function range(): array
    {
        return app(AttendanceReportQuery::class)->resolveRange($this->requestedRange['start'], $this->requestedRange['end']);
    }

    /**
     * Count the school's working days in the range, excluding weekly offs and holidays.
     */
    #[Computed]
    public function workingDays(): int
    {
        if (! $this->range['academic_year'] instanceof AcademicYear) {
            return 0;
        }

        return $this->rangeCalendar()->workingDayCount($this->range['start'], $this->range['end']);
    }

    /**
     * Total each visible section's registers over the range.
     *
     * @return list<SectionReportRow>
     */
    #[Computed]
    public function sectionRows(): array
    {
        $academicYear = $this->range['academic_year'];

        if (! $academicYear instanceof AcademicYear) {
            return [];
        }

        return app(AttendanceReportQuery::class)->sectionRows(
            $this->school,
            $academicYear,
            $this->range['start'],
            $this->range['end'],
            $this->classTeacherScope(),
        );
    }

    /**
     * List the visible students whose attendance over the range is below the minimum.
     *
     * @return list<StudentReportRow>
     */
    #[Computed]
    public function studentsBelowThreshold(): array
    {
        $academicYear = $this->range['academic_year'];

        if (! $academicYear instanceof AcademicYear) {
            return [];
        }

        return app(AttendanceReportQuery::class)->studentsBelowThreshold(
            $this->school,
            $academicYear,
            $this->range['start'],
            $this->range['end'],
            $this->classTeacherScope(),
            $this->canViewStudents,
            $this->school->attendanceMinimumPercentage(),
        );
    }

    /**
     * Render the attendance reports tab.
     */
    public function render(): View
    {
        return view('livewire.attendance.reports');
    }

    /**
     * Write the normalized range back so the inputs and the URL show the range in use.
     */
    private function applyRequestedRange(): void
    {
        $range = $this->normalizedRange();
        $this->rangeStart = $range['start'];
        $this->rangeEnd = $range['end'];
    }

    /**
     * Default to this month so far. Swap reversed dates and cap the end at today.
     *
     * @return array{start: string, end: string}
     */
    private function normalizedRange(): array
    {
        $today = $this->todayStr;
        $end = $this->validDate($this->rangeEnd) ?? $today;
        $end = min($end, $today);
        $start = $this->validDate($this->rangeStart) ?? substr($end, 0, 8).'01';

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return ['start' => $start, 'end' => $end];
    }

    private function validDate(mixed $value): ?string
    {
        return IndianDate::parseDatabaseDate(is_string($value) ? $value : null)?->toDateString();
    }

    /**
     * Get the current academic year's first day, if the school has a current year.
     */
    private function currentYearStart(): ?string
    {
        $academicYear = AcademicYear::query()->current()->first(['id', 'starts_on']);

        return $academicYear?->starts_on->toDateString();
    }

    /**
     * Load the school calendar for the selected range once per request.
     */
    private function rangeCalendar(): SchoolCalendar
    {
        return $this->resolvedCalendar ??= app(SchoolCalendarQuery::class)->forRange($this->school, $this->range['start'], $this->range['end']);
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
     * Forget every range-dependent computed value after the range changes.
     */
    private function clearRangeCaches(): void
    {
        $this->resolvedCalendar = null;

        unset(
            $this->requestedRange,
            $this->range,
            $this->workingDays,
            $this->sectionRows,
            $this->studentsBelowThreshold,
        );
    }
}
