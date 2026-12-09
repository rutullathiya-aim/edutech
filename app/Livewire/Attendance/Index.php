<?php

namespace App\Livewire\Attendance;

use App\Actions\Attendance\ExportMonthlyRegister;
use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Daily attendance overview and date-range section summary report.
 *
 * @property-read School $school
 * @property-read string $todayStr
 * @property-read string $currentMonthStr
 * @property-read bool $canManage
 * @property-read array{academic_year: AcademicYear|null, holiday_name: string|null, non_working_label: string|null} $dayContext
 * @property-read AcademicYear|null $academicYear
 * @property-read string|null $holidayName
 * @property-read string|null $nonWorkingLabel
 * @property-read Collection<int, array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}> $allSectionRows
 * @property-read Collection<int, array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}> $sectionRows
 * @property-read array{total_sections: int, marked_sections: int, unmarked_sections: int, present: int, absent: int, late: int, half_day: int, leave: int, marked_students: int, percentage: float|null} $schoolSummary
 * @property-read array{academic_year: AcademicYear|null, effective_start: string, effective_end: string, was_clamped: bool, rows: Collection<int, array{section: Section, session_count: int, present: int, absent: int, late: int, half_day: int, leave: int, percentage: float|null}>} $rangeReport
 * @property-read Collection<int, array{section: Section, session_count: int, present: int, absent: int, late: int, half_day: int, leave: int, percentage: float|null}> $rangeSectionRows
 */
#[Title('Attendance')]
class Index extends Component
{
    #[Url(except: 'daily')]
    public string $viewMode = 'daily';

    #[Url(except: '')]
    public string $date = '';

    #[Url(except: false)]
    public bool $onlyUnmarked = false;

    #[Url(except: '')]
    public string $rangeStart = '';

    #[Url(except: '')]
    public string $rangeEnd = '';

    public string $exportMonth = '';

    /**
     * Re-verify attendance-view permission on mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AttendanceSession::class);
    }

    /**
     * Normalize the initial view mode, active date, reporting range, and export month.
     */
    public function mount(): void
    {
        $this->viewMode = in_array($this->viewMode, ['daily', 'range'], true) ? $this->viewMode : 'daily';
        $this->date = $this->normalizeDate($this->date);
        $this->normalizeRangeDates();
        $this->exportMonth = $this->defaultExportMonth();
    }

    /**
     * Validate viewMode updates from Livewire bindings and clear cached range data.
     */
    public function updatedViewMode(mixed $value): void
    {
        $this->applyViewMode($value);
    }

    /**
     * Validate date changes from the admin date picker cleanly.
     */
    public function updatedDate(): void
    {
        $this->date = $this->normalizeDate($this->date);
        $this->exportMonth = substr($this->date, 0, 7);
        $this->clearDayComputedCaches();
    }

    /**
     * Normalize range start edits and keep rangeStart <= rangeEnd.
     */
    public function updatedRangeStart(): void
    {
        $this->normalizeRangeDates();
        $this->clearRangeComputedCaches();
    }

    /**
     * Normalize range end edits and keep rangeStart <= rangeEnd.
     */
    public function updatedRangeEnd(): void
    {
        $this->normalizeRangeDates();
        $this->exportMonth = substr($this->rangeEnd, 0, 7);
        $this->clearRangeComputedCaches();
    }

    /**
     * Keep the selected monthly export month valid (YYYY-MM).
     */
    public function updatedExportMonth(): void
    {
        $this->exportMonth = $this->normalizeExportMonth($this->exportMonth);
    }

    /**
     * Reset filtered rows when toggling the "Not marked only" filter.
     */
    public function updatedOnlyUnmarked(): void
    {
        unset($this->sectionRows);
    }

    /**
     * Switch between daily register and date-range overview modes cleanly.
     */
    public function setViewMode(mixed $mode): void
    {
        $this->applyViewMode($mode);
    }

    /**
     * Export a section's monthly attendance register as an XLSX file.
     */
    public function exportMonthlyRegister(mixed $sectionId, ExportMonthlyRegister $exporter): StreamedResponse
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (! is_string($sectionId) || ! Str::isUlid($sectionId)) {
            abort(404);
        }

        $section = Section::query()
            ->with('schoolClass:id,name')
            ->findOrFail($sectionId);

        $this->authorize('export', [AttendanceSession::class, $section]);

        $month = $this->normalizeExportMonth($this->exportMonth);
        $this->exportMonth = $month;

        return $exporter->toDownloadResponse($actor, $section, $month);
    }

    /**
     * Get the current school tenant.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get today's calendar date (Y-m-d) in India Standard Time.
     */
    #[Computed]
    public function todayStr(): string
    {
        return $this->school->today()->toDateString();
    }

    /**
     * Get the current calendar month (Y-m) in India Standard Time.
     */
    #[Computed]
    public function currentMonthStr(): string
    {
        return $this->school->today()->format('Y-m');
    }

    /**
     * Determine whether the current user has full attendance management privileges.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
    }

    /**
     * Resolve covering academic year, holiday, and weekly-off status in a non-null array so #[Computed] caches natively.
     *
     * @return array{academic_year: AcademicYear|null, holiday_name: string|null, non_working_label: string|null}
     */
    #[Computed]
    public function dayContext(): array
    {
        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $this->date, IndianDate::TIMEZONE);
        $nextDateStr = $parsedDate instanceof CarbonImmutable
            ? $parsedDate->addDay()->toDateString()
            : $this->date;

        $academicYear = AcademicYear::query()
            ->where('starts_on', '<', $nextDateStr)
            ->where('ends_on', '>=', $this->date)
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->first();

        $rawHoliday = Holiday::query()
            ->where('date', $this->date)
            ->value('name');

        $holidayName = is_string($rawHoliday) && $rawHoliday !== '' ? $rawHoliday : null;

        $nonWorkingLabel = $parsedDate instanceof CarbonImmutable && $this->school->isWeeklyOff($parsedDate)
            ? $parsedDate->format('l')
            : $holidayName;

        return [
            'academic_year' => $academicYear,
            'holiday_name' => $holidayName,
            'non_working_label' => $nonWorkingLabel,
        ];
    }

    /**
     * Get the academic year covering the selected date.
     */
    #[Computed]
    public function academicYear(): ?AcademicYear
    {
        return $this->dayContext['academic_year'];
    }

    /**
     * Get any planned school holiday on the selected date.
     */
    #[Computed]
    public function holidayName(): ?string
    {
        return $this->dayContext['holiday_name'];
    }

    /**
     * Get the weekday or holiday label if the selected date is a non-working day.
     */
    #[Computed]
    public function nonWorkingLabel(): ?string
    {
        return $this->dayContext['non_working_label'];
    }

    /**
     * Fetch all visible section attendance rows for the selected date in a constant query budget.
     *
     * @return Collection<int, array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}>
     */
    #[Computed]
    public function allSectionRows(): Collection
    {
        $academicYear = $this->academicYear;

        if (! $academicYear instanceof AcademicYear) {
            return collect();
        }

        $sectionsQuery = Section::query()
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->where('sections.academic_year_id', $academicYear->id)
            ->select('sections.*')
            ->with([
                'schoolClass:id,name,sort_order',
                'classTeacher:id,name',
            ])
            ->orderBy('classes.sort_order')
            ->orderBy('classes.name')
            ->orderBy('sections.name');

        if (! $this->canManage) {
            $sectionsQuery->where('sections.class_teacher_user_id', auth()->id());
        }

        $sections = $sectionsQuery->get();

        if ($sections->isEmpty()) {
            return collect();
        }

        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $this->date, IndianDate::TIMEZONE);
        $nextDateStr = $parsedDate instanceof CarbonImmutable
            ? $parsedDate->addDay()->toDateString()
            : $this->date;

        $sessionsQuery = AttendanceSession::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('date', $this->date);

        $countsQuery = DB::table('enrollments')
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $academicYear->id)
            ->where('enrolled_on', '<', $nextDateStr)
            ->where(static function ($query) use ($nextDateStr): void {
                $query->whereNull('left_on')
                    ->orWhere('left_on', '>=', $nextDateStr);
            });

        if (! $this->canManage) {
            $sectionIds = $sections->modelKeys();
            $sessionsQuery->whereIn('section_id', $sectionIds);
            $countsQuery->whereIn('section_id', $sectionIds);
        }

        $sessionsBySection = $sessionsQuery
            ->get()
            ->keyBy('section_id');

        $countsBySection = $countsQuery
            ->selectRaw('section_id, COUNT(*) as student_count')
            ->groupBy('section_id')
            ->pluck('student_count', 'section_id');

        /** @var list<array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}> $rows */
        $rows = [];

        foreach ($sections as $section) {
            /** @var AttendanceSession|null $session */
            $session = $sessionsBySection->get($section->id);
            $rawCount = $countsBySection->get($section->id);
            $studentCount = is_numeric($rawCount) ? (int) $rawCount : 0;

            if (! $session instanceof AttendanceSession) {
                $rows[] = [
                    'section' => $section,
                    'session' => null,
                    'student_count' => $studentCount,
                    'marked_count' => 0,
                    'present_like_count' => 0,
                    'percentage' => null,
                ];

                continue;
            }

            $markedCount = $session->present_count
                + $session->absent_count
                + $session->late_count
                + $session->half_day_count
                + $session->leave_count;

            $rows[] = [
                'section' => $section,
                'session' => $session,
                'student_count' => $studentCount,
                'marked_count' => $markedCount,
                'present_like_count' => $session->present_count + $session->late_count,
                'percentage' => AttendanceStatus::weightedPercentage(
                    $session->present_count,
                    $session->absent_count,
                    $session->late_count,
                    $session->half_day_count,
                    $session->leave_count,
                ),
            ];
        }

        return collect($rows);
    }

    /**
     * Filter visible section rows according to the "Not marked only" toggle.
     *
     * @return Collection<int, array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}>
     */
    #[Computed]
    public function sectionRows(): Collection
    {
        if (! ($this->canManage && $this->onlyUnmarked)) {
            return $this->allSectionRows;
        }

        /** @var list<array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}> $filtered */
        $filtered = [];

        foreach ($this->allSectionRows as $row) {
            if (! $row['session'] instanceof AttendanceSession) {
                $filtered[] = $row;
            }
        }

        return collect($filtered);
    }

    /**
     * Compute school-wide summary metrics across all marked sessions for the chosen date.
     *
     * @return array{total_sections: int, marked_sections: int, unmarked_sections: int, present: int, absent: int, late: int, half_day: int, leave: int, marked_students: int, percentage: float|null}
     */
    #[Computed]
    public function schoolSummary(): array
    {
        $allRows = $this->allSectionRows;

        if ($allRows->isEmpty()) {
            return [
                'total_sections' => 0,
                'marked_sections' => 0,
                'unmarked_sections' => 0,
                'present' => 0,
                'absent' => 0,
                'late' => 0,
                'half_day' => 0,
                'leave' => 0,
                'marked_students' => 0,
                'percentage' => null,
            ];
        }

        $present = 0;
        $absent = 0;
        $late = 0;
        $halfDay = 0;
        $leave = 0;
        $markedSections = 0;

        foreach ($allRows as $row) {
            $session = $row['session'];

            if (! $session instanceof AttendanceSession) {
                continue;
            }

            $markedSections++;
            $present += $session->present_count;
            $absent += $session->absent_count;
            $late += $session->late_count;
            $halfDay += $session->half_day_count;
            $leave += $session->leave_count;
        }

        $markedStudents = $present + $absent + $late + $halfDay + $leave;
        $totalSections = $allRows->count();

        return [
            'total_sections' => $totalSections,
            'marked_sections' => $markedSections,
            'unmarked_sections' => max(0, $totalSections - $markedSections),
            'present' => $present,
            'absent' => $absent,
            'late' => $late,
            'half_day' => $halfDay,
            'leave' => $leave,
            'marked_students' => $markedStudents,
            'percentage' => AttendanceStatus::weightedPercentage($present, $absent, $late, $halfDay, $leave),
        ];
    }

    /**
     * Resolve the overlapping academic year, clamp the range to its boundaries, and aggregate section attendance.
     *
     * @return array{academic_year: AcademicYear|null, effective_start: string, effective_end: string, was_clamped: bool, rows: Collection<int, array{section: Section, session_count: int, present: int, absent: int, late: int, half_day: int, leave: int, percentage: float|null}>}
     */
    #[Computed]
    public function rangeReport(): array
    {
        if ($this->viewMode !== 'range') {
            return [
                'academic_year' => null,
                'effective_start' => $this->rangeStart,
                'effective_end' => $this->rangeEnd,
                'was_clamped' => false,
                'rows' => collect(),
            ];
        }

        $parsedRangeEnd = CarbonImmutable::createFromFormat('!Y-m-d', $this->rangeEnd, IndianDate::TIMEZONE);
        $nextRangeEndStr = $parsedRangeEnd instanceof CarbonImmutable
            ? $parsedRangeEnd->addDay()->toDateString()
            : $this->rangeEnd;

        $academicYear = AcademicYear::query()
            ->where('starts_on', '<', $nextRangeEndStr)
            ->where('ends_on', '>=', $this->rangeStart)
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->first();

        if (! $academicYear instanceof AcademicYear) {
            return [
                'academic_year' => null,
                'effective_start' => $this->rangeStart,
                'effective_end' => $this->rangeEnd,
                'was_clamped' => false,
                'rows' => collect(),
            ];
        }

        $yearStart = $academicYear->starts_on->toDateString();
        $yearEnd = $academicYear->ends_on->toDateString();
        $effectiveStart = max($this->rangeStart, $yearStart);
        $effectiveEnd = min($this->rangeEnd, $yearEnd);
        $wasClamped = $effectiveStart !== $this->rangeStart || $effectiveEnd !== $this->rangeEnd;

        if ($effectiveStart > $effectiveEnd) {
            return [
                'academic_year' => $academicYear,
                'effective_start' => $effectiveStart,
                'effective_end' => $effectiveEnd,
                'was_clamped' => $wasClamped,
                'rows' => collect(),
            ];
        }

        $sectionsQuery = Section::query()
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->where('sections.academic_year_id', $academicYear->id)
            ->select('sections.*')
            ->with([
                'schoolClass:id,name,sort_order',
                'classTeacher:id,name',
            ])
            ->orderBy('classes.sort_order')
            ->orderBy('classes.name')
            ->orderBy('sections.name');

        if (! $this->canManage) {
            $sectionsQuery->where('sections.class_teacher_user_id', auth()->id());
        }

        $sections = $sectionsQuery->get();

        if ($sections->isEmpty()) {
            return [
                'academic_year' => $academicYear,
                'effective_start' => $effectiveStart,
                'effective_end' => $effectiveEnd,
                'was_clamped' => $wasClamped,
                'rows' => collect(),
            ];
        }

        $aggregatesQuery = DB::table('attendance_sessions')
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $academicYear->id)
            ->where('date', '>=', $effectiveStart)
            ->where('date', '<=', $effectiveEnd);

        if (! $this->canManage) {
            $aggregatesQuery->whereIn('section_id', $sections->modelKeys());
        }

        $aggregates = $aggregatesQuery
            ->selectRaw('section_id, COUNT(*) as session_count, COALESCE(SUM(present_count), 0) as present_sum, COALESCE(SUM(absent_count), 0) as absent_sum, COALESCE(SUM(late_count), 0) as late_sum, COALESCE(SUM(half_day_count), 0) as half_day_sum, COALESCE(SUM(leave_count), 0) as leave_sum')
            ->groupBy('section_id')
            ->get()
            ->keyBy('section_id');

        /** @var list<array{section: Section, session_count: int, present: int, absent: int, late: int, half_day: int, leave: int, percentage: float|null}> $rows */
        $rows = [];

        foreach ($sections as $section) {
            $stats = $aggregates->get($section->id);

            $sessionCount = $stats !== null && is_numeric($stats->session_count) ? (int) $stats->session_count : 0;
            $present = $stats !== null && is_numeric($stats->present_sum) ? (int) $stats->present_sum : 0;
            $absent = $stats !== null && is_numeric($stats->absent_sum) ? (int) $stats->absent_sum : 0;
            $late = $stats !== null && is_numeric($stats->late_sum) ? (int) $stats->late_sum : 0;
            $halfDay = $stats !== null && is_numeric($stats->half_day_sum) ? (int) $stats->half_day_sum : 0;
            $leave = $stats !== null && is_numeric($stats->leave_sum) ? (int) $stats->leave_sum : 0;

            $rows[] = [
                'section' => $section,
                'session_count' => $sessionCount,
                'present' => $present,
                'absent' => $absent,
                'late' => $late,
                'half_day' => $halfDay,
                'leave' => $leave,
                'percentage' => AttendanceStatus::weightedPercentage($present, $absent, $late, $halfDay, $leave),
            ];
        }

        return [
            'academic_year' => $academicYear,
            'effective_start' => $effectiveStart,
            'effective_end' => $effectiveEnd,
            'was_clamped' => $wasClamped,
            'rows' => collect($rows),
        ];
    }

    /**
     * Expose the aggregated section attendance rows from the active range report.
     *
     * @return Collection<int, array{section: Section, session_count: int, present: int, absent: int, late: int, half_day: int, leave: int, percentage: float|null}>
     */
    #[Computed]
    public function rangeSectionRows(): Collection
    {
        return $this->rangeReport['rows'];
    }

    /**
     * Render the attendance overview page.
     */
    public function render(): View
    {
        return view('livewire.attendance.index');
    }

    /**
     * Normalize view mode selection, update the export month when entering range view, and clear caches.
     */
    private function applyViewMode(mixed $mode): void
    {
        $resolved = is_string($mode) && in_array($mode, ['daily', 'range'], true) ? $mode : 'daily';
        $this->viewMode = $resolved;

        if ($resolved === 'range') {
            $this->exportMonth = substr($this->rangeEnd, 0, 7);
        }

        $this->clearRangeComputedCaches();
    }

    /**
     * Forget cached daily register computed properties.
     */
    private function clearDayComputedCaches(): void
    {
        unset(
            $this->dayContext,
            $this->academicYear,
            $this->holidayName,
            $this->nonWorkingLabel,
            $this->allSectionRows,
            $this->sectionRows,
            $this->schoolSummary,
        );
    }

    /**
     * Forget cached date-range report computed properties.
     */
    private function clearRangeComputedCaches(): void
    {
        unset($this->rangeReport, $this->rangeSectionRows);
    }

    /**
     * Clamp date selection to valid non-future Y-m-d strings in India Standard Time (and today for teachers).
     */
    private function normalizeDate(string $candidate): string
    {
        $todayStr = $this->todayStr;

        if (! $this->canManage || $candidate === '') {
            return $todayStr;
        }

        return $this->parseValidNonFutureDate($candidate, $todayStr) ?? $todayStr;
    }

    /**
     * Normalize date-range overview bounds (defaulting to current calendar month through today).
     */
    private function normalizeRangeDates(): void
    {
        $today = $this->school->today();
        $todayStr = $today->toDateString();
        $defaultStart = $today->startOfMonth()->toDateString();

        $parsedEnd = $this->parseValidNonFutureDate($this->rangeEnd, $todayStr) ?? $todayStr;
        $parsedStart = $this->parseValidNonFutureDate($this->rangeStart, $todayStr) ?? $defaultStart;

        if ($parsedStart > $parsedEnd) {
            $parsedStart = $parsedEnd;
        }

        $this->rangeStart = $parsedStart;
        $this->rangeEnd = $parsedEnd;
    }

    /**
     * Validate a Y-m-d date string and clamp future dates to today.
     */
    private function parseValidNonFutureDate(string $candidate, string $maxDate): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $candidate, IndianDate::TIMEZONE);

        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $candidate) {
            return null;
        }

        return $candidate > $maxDate ? $maxDate : $candidate;
    }

    /**
     * Normalize a YYYY-MM month selection, clamping future months and falling back to defaultExportMonth.
     */
    private function normalizeExportMonth(string $candidate): string
    {
        $trimmed = trim($candidate);

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $trimmed) !== 1) {
            return $this->defaultExportMonth();
        }

        $maxMonth = $this->currentMonthStr;

        return $trimmed > $maxMonth ? $maxMonth : $trimmed;
    }

    /**
     * Default to the previous month during days 1-5 of a new month in daily view so teachers can finish prior-month registers easily.
     */
    private function defaultExportMonth(): string
    {
        if ($this->viewMode === 'range') {
            return substr($this->rangeEnd, 0, 7);
        }

        $today = $this->school->today();

        if ($today->day <= 5 && $this->date === $today->toDateString()) {
            return $today->subMonth()->format('Y-m');
        }

        return substr($this->date !== '' ? $this->date : $this->todayStr, 0, 7);
    }
}
