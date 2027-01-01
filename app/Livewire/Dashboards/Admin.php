<?php

namespace App\Livewire\Dashboards;

use App\Enums\AttendanceRegisterFilter;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\StaffStatusFilter;
use App\Livewire\Dashboards\Concerns\AuthorizesDashboardRole;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Queries\AttendanceOverviewQuery;
use App\Queries\StaffDirectoryQuery;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Dashboard for the people who run the school (Owner and Admin).
 *
 * Rendered inside the main Dashboard page, so it has no route, layout or title of its own.
 * Only an Owner or Admin gets past boot(), so nothing below checks the role again. The tiles
 * still check their own permissions, so a tile hides itself if a role ever loses one.
 *
 * @phpstan-import-type DaySummary from AttendanceOverviewQuery
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read int|null $trialDaysRemaining
 * @property-read bool $canViewSetupCounts
 * @property-read array{active_classes: int, current_year_sections: int, active_subjects: int, current_year_students: int} $setupStats
 * @property-read array{students: int|null, teachers: int|null, staff: int|null, students_url: string, teachers_url: string, staff_url: string} $headlineCounts
 * @property-read bool $canViewAttendanceTiles
 * @property-read bool $canViewFeeTiles
 * @property-read array{summary: DaySummary, expected_sections: int, holiday_name: string|null, non_working_label: string|null, all_url: string, unmarked_url: string}|null $attendanceOverview
 * @property-read array{today_paise: int, today_count: int, month_paise: int, month_count: int, outstanding_paise: int, overdue_installments_count: int, day_book_url: string, month_book_url: string, defaulters_url: string} $feeOverview
 */
class Admin extends Component
{
    use AuthorizesDashboardRole;

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Allow only an Owner or Admin of the current school, on every request.
     */
    public function boot(): void
    {
        $this->ensureUserHoldsRole(SchoolRole::Owner, SchoolRole::Admin);
    }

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
     * Calculate remaining calendar trial days in India Standard Time, or null if expired or inactive.
     *
     * Only Owners and Admins reach this component, so a non-null value means the trial banner shows.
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

        $today = IndianDate::today();
        $endDate = $school->trial_ends_at->startOfDay();
        $daysRemaining = (int) round($today->diffInDays($endDate, false));

        return $daysRemaining >= 0 ? $daysRemaining : null;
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

        return $user->can('viewAny', SchoolClass::class)
            || $user->can('viewAny', Section::class)
            || $user->can('viewAny', Subject::class)
            || $user->can('viewAny', Student::class);
    }

    /**
     * Load the school's setup summary counts in O(1) scoped queries.
     *
     * @return array{active_classes: int, current_year_sections: int, active_subjects: int, current_year_students: int}
     */
    #[Computed]
    public function setupStats(): array
    {
        $currentAcademicYear = $this->currentAcademicYear;

        $statsQuery = DB::query()
            ->selectSub(SchoolClass::query()->active()->selectRaw('COUNT(*)'), 'active_classes')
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
            'active_classes' => $row !== null && is_numeric($row->active_classes) ? (int) $row->active_classes : 0,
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
     * Count the students enrolled this year, the active teachers, and the active staff, with the pages that list them.
     *
     * A count is null when the user may not open the directory it comes from, so its card stays hidden.
     *
     * @return array{students: int|null, teachers: int|null, staff: int|null, students_url: string, teachers_url: string, staff_url: string}
     */
    #[Computed]
    public function headlineCounts(): array
    {
        $user = auth()->user();
        $schoolId = $this->school->id;
        $canViewStudents = $user?->can('viewAny', Student::class) ?? false;
        $canViewStaff = $user?->can('viewAny', Membership::class) ?? false;
        $staffHeadcount = $canViewStaff ? app(StaffDirectoryQuery::class)->activeHeadcount($schoolId, SchoolRole::Teacher) : null;

        return [
            'students' => $canViewStudents ? $this->setupStats['current_year_students'] : null,
            'teachers' => $staffHeadcount['with_role'] ?? null,
            'staff' => $staffHeadcount['staff'] ?? null,
            'students_url' => route('students.index', ['school' => $schoolId]),
            'teachers_url' => route('staff.index', ['school' => $schoolId, 'role' => SchoolRole::Teacher->value, 'status' => StaffStatusFilter::Active->value]),
            'staff_url' => route('staff.index', ['school' => $schoolId, 'status' => StaffStatusFilter::Active->value]),
        ];
    }

    /**
     * Determine whether the signed-in user should see school-wide daily attendance tiles.
     */
    #[Computed]
    public function canViewAttendanceTiles(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
    }

    /**
     * Total today's registers across the school, with the holiday or weekly off that means no attendance today.
     *
     * Null when the school has no current year or no academic year covers today. Sections with no students and no register
     * are left out of the expected count.
     *
     * @return array{summary: DaySummary, expected_sections: int, holiday_name: string|null, non_working_label: string|null, all_url: string, unmarked_url: string}|null
     */
    #[Computed]
    public function attendanceOverview(): ?array
    {
        $currentAcademicYear = $this->currentAcademicYear;

        if (! $this->canViewAttendanceTiles || ! $currentAcademicYear instanceof AcademicYear) {
            return null;
        }

        $school = $this->school;
        $todayStr = $school->today()->toDateString();
        $query = app(AttendanceOverviewQuery::class);
        $dayContext = $query->dayContext($school, $todayStr, $currentAcademicYear);
        $academicYear = $dayContext['academic_year'];

        if (! $academicYear instanceof AcademicYear) {
            return null;
        }

        $summary = $query->summarize($query->sectionRows($school, $academicYear, $todayStr));

        return [
            'summary' => $summary,
            'expected_sections' => $summary['expected_sections'],
            'holiday_name' => $dayContext['holiday_name'],
            'non_working_label' => $dayContext['non_working_label'],
            'all_url' => route('attendance.index', ['school' => $school->id]),
            'unmarked_url' => route('attendance.index', ['school' => $school->id, 'status' => AttendanceRegisterFilter::NotMarked->value]),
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
     * Render the admin dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.admin');
    }
}
