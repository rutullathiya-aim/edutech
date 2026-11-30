<?php

namespace App\Livewire\Attendance;

use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\School;
use App\Models\Section;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * @property-read School $school
 * @property-read string $todayStr
 * @property-read string $timezone
 * @property-read bool $canManage
 * @property-read AcademicYear|null $academicYear
 * @property-read string|null $holidayName
 * @property-read string|null $nonWorkingLabel
 * @property-read Collection<int, array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}> $allSectionRows
 * @property-read Collection<int, array{section: Section, session: AttendanceSession|null, student_count: int, marked_count: int, present_like_count: int, percentage: float|null}> $sectionRows
 * @property-read array{total_sections: int, marked_sections: int, unmarked_sections: int, present: int, absent: int, late: int, half_day: int, leave: int, marked_students: int, percentage: float|null} $schoolSummary
 */
#[Title('Attendance')]
class Index extends Component
{
    #[Url(except: '')]
    public string $date = '';

    public bool $onlyUnmarked = false;

    private bool $academicYearLoaded = false;

    private ?AcademicYear $resolvedAcademicYear = null;

    private bool $holidayLoaded = false;

    private ?string $resolvedHolidayName = null;

    /**
     * Authorize viewing daily attendance and normalize the active date in the school timezone.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', AttendanceSession::class);

        $this->date = $this->normalizeDate($this->date);
    }

    /**
     * Validate date changes from the admin date picker cleanly.
     */
    public function updatedDate(): void
    {
        $this->date = $this->normalizeDate($this->date);
        $this->academicYearLoaded = false;
        $this->resolvedAcademicYear = null;
        $this->holidayLoaded = false;
        $this->resolvedHolidayName = null;
        unset($this->academicYear, $this->holidayName, $this->nonWorkingLabel, $this->allSectionRows, $this->sectionRows, $this->schoolSummary);
    }

    /**
     * Reset filtered rows when toggling the "Not marked only" filter.
     */
    public function updatedOnlyUnmarked(): void
    {
        unset($this->sectionRows);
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
     * Get the school's configured timezone string.
     */
    #[Computed]
    public function timezone(): string
    {
        return $this->school->timezone !== '' ? $this->school->timezone : 'Asia/Kolkata';
    }

    /**
     * Get today's calendar date (Y-m-d) in the school's timezone.
     */
    #[Computed]
    public function todayStr(): string
    {
        return $this->school->today()->toDateString();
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
     * Find the academic year covering the selected date.
     */
    #[Computed]
    public function academicYear(): ?AcademicYear
    {
        if (! $this->academicYearLoaded) {
            $this->resolvedAcademicYear = AcademicYear::query()
                ->whereDate('starts_on', '<=', $this->date)
                ->whereDate('ends_on', '>=', $this->date)
                ->orderByDesc('is_current')
                ->orderByDesc('starts_on')
                ->first();
            $this->academicYearLoaded = true;
        }

        return $this->resolvedAcademicYear;
    }

    /**
     * Look up any planned school holiday on the selected date.
     */
    #[Computed]
    public function holidayName(): ?string
    {
        if (! $this->holidayLoaded) {
            $name = Holiday::query()
                ->whereDate('date', $this->date)
                ->value('name');

            $this->resolvedHolidayName = is_string($name) && $name !== '' ? $name : null;
            $this->holidayLoaded = true;
        }

        return $this->resolvedHolidayName;
    }

    /**
     * Return the weekday/holiday label if the selected date is normally a non-working day.
     */
    #[Computed]
    public function nonWorkingLabel(): ?string
    {
        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $this->date, $this->timezone);

        if ($parsedDate instanceof CarbonImmutable && $this->school->isWeeklyOff($parsedDate)) {
            return $parsedDate->format('l');
        }

        return $this->holidayName;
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
            ->join('grades', 'grades.id', '=', 'sections.grade_id')
            ->where('sections.academic_year_id', $academicYear->id)
            ->select('sections.*')
            ->with([
                'grade:id,name,sort_order',
                'classTeacher:id,name',
            ])
            ->orderBy('grades.sort_order')
            ->orderBy('grades.name')
            ->orderBy('sections.name');

        if (! $this->canManage) {
            $sectionsQuery->where('sections.class_teacher_user_id', auth()->id());
        }

        $sections = $sectionsQuery->get();

        if ($sections->isEmpty()) {
            return collect();
        }

        $date = $this->date;

        $sessionsBySection = AttendanceSession::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('date', $date)
            ->with('updatedBy:id,name')
            ->get()
            ->keyBy('section_id');

        $countsBySection = DB::table('enrollments')
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $academicYear->id)
            ->whereDate('enrolled_on', '<=', $date)
            ->where(static function ($query) use ($date): void {
                $query->whereNull('left_on')
                    ->orWhereDate('left_on', '>', $date);
            })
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

            $weightedPresent = $session->present_count
                + $session->late_count
                + (0.5 * $session->half_day_count);

            $percentage = $markedCount > 0
                ? round(($weightedPresent / $markedCount) * 100, 1)
                : null;

            $rows[] = [
                'section' => $section,
                'session' => $session,
                'student_count' => $studentCount,
                'marked_count' => $markedCount,
                'present_like_count' => $session->present_count + $session->late_count,
                'percentage' => $percentage,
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
        $weightedPresent = $present + $late + (0.5 * $halfDay);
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
            'percentage' => $markedStudents > 0 ? round(($weightedPresent / $markedStudents) * 100, 1) : null,
        ];
    }

    /**
     * Clamp date selection to valid non-future Y-m-d strings in the school timezone (and today for teachers).
     */
    private function normalizeDate(string $candidate): string
    {
        $todayStr = $this->todayStr;

        if (! $this->canManage || $candidate === '') {
            return $todayStr;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate) !== 1) {
            return $todayStr;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $candidate, $this->timezone);

        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $candidate) {
            return $todayStr;
        }

        return $candidate > $todayStr ? $todayStr : $candidate;
    }

    public function render(): View
    {
        return view('livewire.attendance.index');
    }
}
