<?php

namespace App\Livewire;

use App\Enums\AttendanceStatus;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\Grade;
use App\Models\Holiday;
use App\Models\Membership;
use App\Models\School;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read int|null $trialDaysRemaining
 * @property-read bool $canSeeTrialBanner
 * @property-read bool $canViewSetupCounts
 * @property-read bool $canManageAnySetup
 * @property-read array{active_grades: int, current_year_sections: int, active_subjects: int, current_year_students: int} $setupStats
 * @property-read bool $everyActiveGradeHasSubject
 * @property-read bool $everyCurrentYearSectionHasClassTeacher
 * @property-read bool $everyActiveGradeHasFeeStructure
 * @property-read bool $hasInvitedActiveStaff
 * @property-read list<array{key: string, label: string, description: string, completed: bool, route: string, ability_model: class-string}> $checklistSteps
 * @property-read int $completedChecklistCount
 * @property-read bool $showChecklist
 * @property-read bool $canViewAttendanceTiles
 * @property-read bool $canViewFeeTiles
 * @property-read bool $canViewTeacherMarkToday
 * @property-read array{today_str: string, total_sections: int, marked_sections: int, unmarked_sections: int, percentage: float|null, is_weekly_off: bool, holiday_name: string|null, non_working_label: string|null, all_url: string, unmarked_url: string} $attendanceOverview
 * @property-read array{today_paise: int, today_count: int, month_paise: int, month_count: int, outstanding_paise: int, overdue_installments_count: int, day_book_url: string, month_book_url: string, defaulters_url: string} $feeOverview
 * @property-read Collection<int, array{section: Section, label: string, session: AttendanceSession|null, percentage: float|null, mark_url: string}> $teacherTodaySections
 */
#[Title('Dashboard')]
class Dashboard extends Component
{
    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Cached setup coverage flags from a single batched check.
     *
     * @var array{missing_subject_grade: bool, missing_teacher_section: bool, missing_fee_grade: bool}|null
     */
    private ?array $resolvedSetupCoverageFlags = null;

    /**
     * Get the currently scoped school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get the current school's active academic year, if one is marked current.
     */
    #[Computed]
    public function currentAcademicYear(): ?AcademicYear
    {
        if (! $this->currentAcademicYearLoaded) {
            $this->resolvedCurrentAcademicYear = AcademicYear::query()
                ->current()
                ->first();
            $this->currentAcademicYearLoaded = true;
        }

        return $this->resolvedCurrentAcademicYear;
    }

    /**
     * Calculate remaining calendar trial days in the school's timezone (defaulting to Asia/Kolkata), or null if expired/inactive.
     */
    #[Computed]
    public function trialDaysRemaining(): ?int
    {
        $school = $this->school;

        if ($school->status !== SchoolStatus::Trial || $school->trial_ends_at === null) {
            return null;
        }

        if ($school->trial_ends_at->lt(now())) {
            return null;
        }

        $timezone = $school->timezone ?: 'Asia/Kolkata';
        $today = now($timezone)->startOfDay();
        $endDate = $school->trial_ends_at->timezone($timezone)->startOfDay();
        $daysRemaining = (int) round($today->diffInDays($endDate, false));

        return $daysRemaining >= 0 ? $daysRemaining : null;
    }

    /**
     * Determine whether the current user should see the trial banner for this school.
     */
    #[Computed]
    public function canSeeTrialBanner(): bool
    {
        if ($this->trialDaysRemaining === null) {
            return false;
        }

        $school = $this->school;
        $user = auth()->user();

        if (! $user instanceof User || getPermissionsTeamId() !== $school->id) {
            return false;
        }

        return $user->hasAnyRole([
            SchoolRole::Owner->value,
            SchoolRole::Admin->value,
        ]);
    }

    /**
     * Determine whether the current user can view any school setup counts.
     */
    #[Computed]
    public function canViewSetupCounts(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $user->can('viewAny', Grade::class)
            || $user->can('viewAny', Section::class)
            || $user->can('viewAny', Subject::class)
            || $user->can('viewAny', Student::class);
    }

    /**
     * Determine whether the current user can manage at least one school setup module.
     */
    #[Computed]
    public function canManageAnySetup(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $user->can('create', AcademicYear::class)
            || $user->can('create', Grade::class)
            || $user->can('create', Section::class)
            || $user->can('create', Subject::class)
            || $user->can('create', Membership::class)
            || $user->can('create', Student::class)
            || $user->can('create', FeeHead::class);
    }

    /**
     * Load the school's setup summary counts in O(1) scoped queries.
     *
     * @return array{active_grades: int, current_year_sections: int, active_subjects: int, current_year_students: int}
     */
    #[Computed]
    public function setupStats(): array
    {
        if (! $this->canViewSetupCounts && ! $this->canManageAnySetup) {
            return [
                'active_grades' => 0,
                'current_year_sections' => 0,
                'active_subjects' => 0,
                'current_year_students' => 0,
            ];
        }

        $currentAcademicYear = $this->currentAcademicYear;

        $statsQuery = DB::query()
            ->selectSub(Grade::query()->active()->selectRaw('COUNT(*)'), 'active_grades')
            ->selectSub(Subject::query()->active()->selectRaw('COUNT(*)'), 'active_subjects');

        if ($currentAcademicYear !== null) {
            $statsQuery
                ->selectSub(
                    Section::query()->where('academic_year_id', $currentAcademicYear->id)->selectRaw('COUNT(*)'),
                    'current_year_sections',
                )
                ->selectSub(
                    Enrollment::query()->where('academic_year_id', $currentAcademicYear->id)->active()->selectRaw('COUNT(*)'),
                    'current_year_students',
                );
        }

        $row = $statsQuery->first();

        return [
            'active_grades' => $row !== null && is_numeric($row->active_grades) ? (int) $row->active_grades : 0,
            'current_year_sections' => $currentAcademicYear !== null && $row !== null && isset($row->current_year_sections) && is_numeric($row->current_year_sections)
                ? (int) $row->current_year_sections
                : 0,
            'active_subjects' => $row !== null && is_numeric($row->active_subjects) ? (int) $row->active_subjects : 0,
            'current_year_students' => $currentAcademicYear !== null && $row !== null && isset($row->current_year_students) && is_numeric($row->current_year_students)
                ? (int) $row->current_year_students
                : 0,
        ];
    }

    /**
     * Resolve missing setup coverage flags for active grades, section teachers, and fee structures in a single query.
     *
     * @return array{missing_subject_grade: bool, missing_teacher_section: bool, missing_fee_grade: bool}
     */
    private function resolveSetupCoverageFlags(): array
    {
        if ($this->resolvedSetupCoverageFlags !== null) {
            return $this->resolvedSetupCoverageFlags;
        }

        $currentAcademicYear = $this->currentAcademicYear;

        $missingSubjectGradeQuery = Grade::query()
            ->active()
            ->whereDoesntHave('gradeSubjects', static function (Builder $query): void {
                $query->whereHas('subject', static function (Builder $subjectQuery): void {
                    $subjectQuery->active();
                });
            })
            ->selectRaw('COUNT(*)');

        $coverageQuery = DB::query()->selectSub($missingSubjectGradeQuery, 'missing_subject_grade');

        if ($currentAcademicYear !== null) {
            $coverageQuery
                ->selectSub(
                    Section::query()
                        ->where('academic_year_id', $currentAcademicYear->id)
                        ->whereNull('class_teacher_user_id')
                        ->selectRaw('COUNT(*)'),
                    'missing_teacher_section',
                )
                ->selectSub(
                    Grade::query()
                        ->active()
                        ->whereDoesntHave('feeStructureLines', static function (Builder $query) use ($currentAcademicYear): void {
                            $query->where('academic_year_id', $currentAcademicYear->id);
                        })
                        ->selectRaw('COUNT(*)'),
                    'missing_fee_grade',
                );
        }

        $row = $coverageQuery->first();

        return $this->resolvedSetupCoverageFlags = [
            'missing_subject_grade' => $row !== null && is_numeric($row->missing_subject_grade) && (int) $row->missing_subject_grade > 0,
            'missing_teacher_section' => $currentAcademicYear !== null && $row !== null && isset($row->missing_teacher_section) && is_numeric($row->missing_teacher_section) && (int) $row->missing_teacher_section > 0,
            'missing_fee_grade' => $currentAcademicYear !== null && $row !== null && isset($row->missing_fee_grade) && is_numeric($row->missing_fee_grade) && (int) $row->missing_fee_grade > 0,
        ];
    }

    /**
     * Determine whether at least one active grade exists and every active grade has subjects.
     */
    #[Computed]
    public function everyActiveGradeHasSubject(): bool
    {
        if (! $this->canManageAnySetup) {
            return false;
        }

        if ($this->setupStats['active_grades'] === 0) {
            return false;
        }

        return ! $this->resolveSetupCoverageFlags()['missing_subject_grade'];
    }

    /**
     * Determine whether the current academic year has sections and every one has an assigned class teacher.
     */
    #[Computed]
    public function everyCurrentYearSectionHasClassTeacher(): bool
    {
        if (! $this->canManageAnySetup) {
            return false;
        }

        $currentAcademicYear = $this->currentAcademicYear;
        $stats = $this->setupStats;

        if ($currentAcademicYear === null || $stats['current_year_sections'] === 0) {
            return false;
        }

        return ! $this->resolveSetupCoverageFlags()['missing_teacher_section'];
    }

    /**
     * Determine whether at least one active grade exists and every active grade has fee structure lines for the current year.
     */
    #[Computed]
    public function everyActiveGradeHasFeeStructure(): bool
    {
        if (! $this->canManageAnySetup) {
            return false;
        }

        $currentAcademicYear = $this->currentAcademicYear;
        $stats = $this->setupStats;

        if ($currentAcademicYear === null || $stats['active_grades'] === 0) {
            return false;
        }

        return ! $this->resolveSetupCoverageFlags()['missing_fee_grade'];
    }

    /**
     * Determine whether at least one non-Owner staff member holds an active membership in this school.
     */
    #[Computed]
    public function hasInvitedActiveStaff(): bool
    {
        if (! $this->canManageAnySetup) {
            return false;
        }

        $schoolId = $this->school->id;

        return Membership::query()
            ->where('school_id', $schoolId)
            ->active()
            ->withSchoolRole([
                SchoolRole::Admin,
                SchoolRole::Accountant,
                SchoolRole::Teacher,
            ], $schoolId)
            ->exists();
    }

    /**
     * Build the ordered school setup checklist steps for school managers.
     *
     * @return list<array{key: string, label: string, description: string, completed: bool, route: string, ability_model: class-string}>
     */
    #[Computed]
    public function checklistSteps(): array
    {
        if (! $this->canManageAnySetup) {
            return [];
        }

        $school = $this->school;
        $stats = $this->setupStats;

        return [
            [
                'key' => 'academic-year',
                'label' => __('Set your current academic year'),
                'description' => __('Create an academic year and mark it as current.'),
                'completed' => $this->currentAcademicYear !== null,
                'route' => route('setup.academic-years', ['school' => $school->id]),
                'ability_model' => AcademicYear::class,
            ],
            [
                'key' => 'grades',
                'label' => __('Add grades'),
                'description' => __('Create at least one active grade or class.'),
                'completed' => $stats['active_grades'] > 0,
                'route' => route('setup.grades', ['school' => $school->id]),
                'ability_model' => Grade::class,
            ],
            [
                'key' => 'sections',
                'label' => __('Add sections for the current year'),
                'description' => __('Create at least one section under the current academic year.'),
                'completed' => $stats['current_year_sections'] > 0,
                'route' => route('setup.sections', ['school' => $school->id]),
                'ability_model' => Section::class,
            ],
            [
                'key' => 'subjects',
                'label' => __('Add subjects'),
                'description' => __('Create at least one active scholastic or co-scholastic subject.'),
                'completed' => $stats['active_subjects'] > 0,
                'route' => route('setup.subjects', ['school' => $school->id]),
                'ability_model' => Subject::class,
            ],
            [
                'key' => 'curriculum',
                'label' => __('Assign subjects to every grade'),
                'description' => __('Make sure every active grade has at least one assigned subject.'),
                'completed' => $this->everyActiveGradeHasSubject,
                'route' => route('setup.subjects', ['school' => $school->id]),
                'ability_model' => Subject::class,
            ],
            [
                'key' => 'staff',
                'label' => __('Invite your staff'),
                'description' => __('Invite and activate at least one admin, accountant, or teacher.'),
                'completed' => $this->hasInvitedActiveStaff,
                'route' => route('staff.index', ['school' => $school->id]),
                'ability_model' => Membership::class,
            ],
            [
                'key' => 'students',
                'label' => __('Add your students'),
                'description' => __('Admit students and place them into sections for the current year.'),
                'completed' => $stats['current_year_students'] > 0,
                'route' => route('students.index', ['school' => $school->id]),
                'ability_model' => Student::class,
            ],
            [
                'key' => 'class-teachers',
                'label' => __('Assign class teachers'),
                'description' => __('Assign a class teacher to every section in the current academic year.'),
                'completed' => $this->everyCurrentYearSectionHasClassTeacher,
                'route' => route('setup.sections', ['school' => $school->id]),
                'ability_model' => Section::class,
            ],
            [
                'key' => 'fee-structure',
                'label' => __('Fee structure set for every grade'),
                'description' => __('Configure fee head and instalment amounts for every active grade in the current year.'),
                'completed' => $this->everyActiveGradeHasFeeStructure,
                'route' => route('fees.setup', ['school' => $school->id]),
                'ability_model' => FeeHead::class,
            ],
        ];
    }

    /**
     * Count how many setup checklist steps have been completed.
     */
    #[Computed]
    public function completedChecklistCount(): int
    {
        $completed = 0;

        foreach ($this->checklistSteps as $step) {
            if ($step['completed']) {
                $completed++;
            }
        }

        return $completed;
    }

    /**
     * Determine whether the setup checklist card should be displayed.
     */
    #[Computed]
    public function showChecklist(): bool
    {
        return $this->canManageAnySetup
            && $this->completedChecklistCount < count($this->checklistSteps);
    }

    /**
     * Determine whether the signed-in user should see school-wide daily attendance tiles (Owner/Admin).
     */
    #[Computed]
    public function canViewAttendanceTiles(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
    }

    /**
     * Determine whether the signed-in user should see the Teacher "Mark today" card.
     */
    #[Computed]
    public function canViewTeacherMarkToday(): bool
    {
        return ! $this->canViewAttendanceTiles
            && (auth()->user()?->can('viewAny', AttendanceSession::class) ?? false);
    }

    /**
     * Load school-wide attendance summary and holiday/weekly-off status for today.
     *
     * @return array{today_str: string, total_sections: int, marked_sections: int, unmarked_sections: int, percentage: float|null, is_weekly_off: bool, holiday_name: string|null, non_working_label: string|null, all_url: string, unmarked_url: string}
     */
    #[Computed]
    public function attendanceOverview(): array
    {
        $school = $this->school;
        $today = $school->today();
        $todayStr = $today->toDateString();
        $isWeeklyOff = $school->isWeeklyOff($today);
        $totalSections = $this->setupStats['current_year_sections'];
        $currentAcademicYear = $this->currentAcademicYear;

        $allUrl = route('attendance.index', ['school' => $school->id]);
        $unmarkedUrl = route('attendance.index', ['school' => $school->id, 'onlyUnmarked' => 1]);

        if (! $this->canViewAttendanceTiles || ! $currentAcademicYear instanceof AcademicYear) {
            return [
                'today_str' => $todayStr,
                'total_sections' => $totalSections,
                'marked_sections' => 0,
                'unmarked_sections' => $totalSections,
                'percentage' => null,
                'is_weekly_off' => $isWeeklyOff,
                'holiday_name' => null,
                'non_working_label' => $isWeeklyOff ? $today->format('l') : null,
                'all_url' => $allUrl,
                'unmarked_url' => $unmarkedUrl,
            ];
        }

        $rawHoliday = Holiday::query()
            ->where('date', $todayStr)
            ->value('name');

        $holidayName = is_string($rawHoliday) && $rawHoliday !== '' ? $rawHoliday : null;
        $nonWorkingLabel = $holidayName ?? ($isWeeklyOff ? $today->format('l') : null);

        $aggregate = DB::table('attendance_sessions')
            ->where('school_id', $school->id)
            ->where('academic_year_id', $currentAcademicYear->id)
            ->where('date', $todayStr)
            ->selectRaw('COUNT(*) as marked_sections, COALESCE(SUM(present_count), 0) as present_sum, COALESCE(SUM(absent_count), 0) as absent_sum, COALESCE(SUM(late_count), 0) as late_sum, COALESCE(SUM(half_day_count), 0) as half_day_sum, COALESCE(SUM(leave_count), 0) as leave_sum')
            ->first();

        $markedSections = $aggregate !== null && is_numeric($aggregate->marked_sections) ? (int) $aggregate->marked_sections : 0;
        $present = $aggregate !== null && is_numeric($aggregate->present_sum) ? (int) $aggregate->present_sum : 0;
        $absent = $aggregate !== null && is_numeric($aggregate->absent_sum) ? (int) $aggregate->absent_sum : 0;
        $late = $aggregate !== null && is_numeric($aggregate->late_sum) ? (int) $aggregate->late_sum : 0;
        $halfDay = $aggregate !== null && is_numeric($aggregate->half_day_sum) ? (int) $aggregate->half_day_sum : 0;
        $leave = $aggregate !== null && is_numeric($aggregate->leave_sum) ? (int) $aggregate->leave_sum : 0;

        return [
            'today_str' => $todayStr,
            'total_sections' => $totalSections,
            'marked_sections' => $markedSections,
            'unmarked_sections' => max(0, $totalSections - $markedSections),
            'percentage' => AttendanceStatus::weightedPercentage($present, $absent, $late, $halfDay, $leave),
            'is_weekly_off' => $isWeeklyOff,
            'holiday_name' => $holidayName,
            'non_working_label' => $nonWorkingLabel,
            'all_url' => $allUrl,
            'unmarked_url' => $unmarkedUrl,
        ];
    }

    /**
     * Determine whether the signed-in user should see fee collection and outstanding summary tiles.
     */
    #[Computed]
    public function canViewFeeTiles(): bool
    {
        return auth()->user()?->can('viewAny', FeeCharge::class) ?? false;
    }

    /**
     * Load today's and this month's collections plus outstanding balances and overdue instalments in 2 queries.
     *
     * @return array{today_paise: int, today_count: int, month_paise: int, month_count: int, outstanding_paise: int, overdue_installments_count: int, day_book_url: string, month_book_url: string, defaulters_url: string}
     */
    #[Computed]
    public function feeOverview(): array
    {
        $school = $this->school;
        $today = $school->today();
        $todayStr = $today->toDateString();
        $monthStartStr = $today->startOfMonth()->toDateString();

        $dayBookUrl = route('fees.reports', [
            'school' => $school->id,
            'tab' => 'day-book',
            'dayBookStart' => $todayStr,
            'dayBookEnd' => $todayStr,
        ]);
        $monthBookUrl = route('fees.reports', [
            'school' => $school->id,
            'tab' => 'day-book',
            'dayBookStart' => $monthStartStr,
            'dayBookEnd' => $todayStr,
        ]);
        $defaultersUrl = route('fees.reports', [
            'school' => $school->id,
            'tab' => 'defaulters',
            'defaultersAsOfDate' => $todayStr,
        ]);

        if (! $this->canViewFeeTiles) {
            return [
                'today_paise' => 0,
                'today_count' => 0,
                'month_paise' => 0,
                'month_count' => 0,
                'outstanding_paise' => 0,
                'overdue_installments_count' => 0,
                'day_book_url' => $dayBookUrl,
                'month_book_url' => $monthBookUrl,
                'defaulters_url' => $defaultersUrl,
            ];
        }

        $receiptAgg = DB::table('fee_receipts')
            ->where('school_id', $school->id)
            ->whereNull('cancelled_at')
            ->where('paid_on', '>=', $monthStartStr)
            ->where('paid_on', '<=', $todayStr)
            ->selectRaw('COALESCE(SUM(CASE WHEN paid_on = ? THEN amount_paise ELSE 0 END), 0) as today_paise, COALESCE(SUM(amount_paise), 0) as month_paise, COUNT(CASE WHEN paid_on = ? THEN 1 ELSE NULL END) as today_count, COUNT(*) as month_count', [$todayStr, $todayStr])
            ->first();

        $chargeAgg = DB::table('fee_charges')
            ->where('school_id', $school->id)
            ->whereNull('cancelled_at')
            ->selectRaw('COALESCE(SUM(CASE WHEN (amount_paise - concession_paise - paid_paise) > 0 THEN (amount_paise - concession_paise - paid_paise) ELSE 0 END), 0) as outstanding_paise, COUNT(DISTINCT CASE WHEN fee_installment_id IS NOT NULL AND due_date < ? AND (amount_paise - concession_paise - paid_paise) > 0 THEN fee_installment_id END) as overdue_installments_count', [$todayStr])
            ->first();

        return [
            'today_paise' => $receiptAgg !== null && is_numeric($receiptAgg->today_paise) ? (int) $receiptAgg->today_paise : 0,
            'today_count' => $receiptAgg !== null && is_numeric($receiptAgg->today_count) ? (int) $receiptAgg->today_count : 0,
            'month_paise' => $receiptAgg !== null && is_numeric($receiptAgg->month_paise) ? (int) $receiptAgg->month_paise : 0,
            'month_count' => $receiptAgg !== null && is_numeric($receiptAgg->month_count) ? (int) $receiptAgg->month_count : 0,
            'outstanding_paise' => $chargeAgg !== null && is_numeric($chargeAgg->outstanding_paise) ? (int) $chargeAgg->outstanding_paise : 0,
            'overdue_installments_count' => $chargeAgg !== null && is_numeric($chargeAgg->overdue_installments_count) ? (int) $chargeAgg->overdue_installments_count : 0,
            'day_book_url' => $dayBookUrl,
            'month_book_url' => $monthBookUrl,
            'defaulters_url' => $defaultersUrl,
        ];
    }

    /**
     * Load today's attendance status for sections assigned to the signed-in class teacher.
     *
     * @return Collection<int, array{section: Section, label: string, session: AttendanceSession|null, percentage: float|null, mark_url: string}>
     */
    #[Computed]
    public function teacherTodaySections(): Collection
    {
        $currentAcademicYear = $this->currentAcademicYear;

        if (! $this->canViewTeacherMarkToday || ! $currentAcademicYear instanceof AcademicYear) {
            return collect();
        }

        $school = $this->school;
        $todayStr = $school->today()->toDateString();

        $sections = Section::query()
            ->join('grades', 'grades.id', '=', 'sections.grade_id')
            ->where('sections.academic_year_id', $currentAcademicYear->id)
            ->where('sections.class_teacher_user_id', auth()->id())
            ->select('sections.*')
            ->with([
                'grade:id,name,sort_order',
                'attendanceSessions' => static function ($query) use ($todayStr): void {
                    $query->where('date', $todayStr);
                },
            ])
            ->orderBy('grades.sort_order')
            ->orderBy('grades.name')
            ->orderBy('sections.name')
            ->get();

        /** @var list<array{section: Section, label: string, session: AttendanceSession|null, percentage: float|null, mark_url: string}> $rows */
        $rows = [];

        foreach ($sections as $section) {
            /** @var AttendanceSession|null $session */
            $session = $section->attendanceSessions->first();
            $percentage = $session instanceof AttendanceSession
                ? AttendanceStatus::weightedPercentage(
                    $session->present_count,
                    $session->absent_count,
                    $session->late_count,
                    $session->half_day_count,
                    $session->leave_count,
                )
                : null;

            $rows[] = [
                'section' => $section,
                'label' => $section->grade->name.' – '.$section->name,
                'session' => $session,
                'percentage' => $percentage,
                'mark_url' => route('attendance.mark', [
                    'school' => $school->id,
                    'section' => $section->id,
                    'date' => $todayStr,
                ]),
            ];
        }

        return collect($rows);
    }

    /**
     * Render the school dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboard');
    }
}
