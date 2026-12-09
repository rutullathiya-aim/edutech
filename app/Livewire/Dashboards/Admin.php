<?php

namespace App\Livewire\Dashboards;

use App\Enums\AttendanceStatus;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Livewire\Dashboards\Concerns\AuthorizesDashboardRole;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\Holiday;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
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
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read int|null $trialDaysRemaining
 * @property-read bool $canViewSetupCounts
 * @property-read array{active_classes: int, current_year_sections: int, active_subjects: int, current_year_students: int} $setupStats
 * @property-read bool $canViewAttendanceTiles
 * @property-read bool $canViewFeeTiles
 * @property-read array{today_str: string, total_sections: int, marked_sections: int, unmarked_sections: int, percentage: float|null, is_weekly_off: bool, holiday_name: string|null, non_working_label: string|null, all_url: string, unmarked_url: string} $attendanceOverview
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
        $endDate = $school->trial_ends_at->timezone(IndianDate::TIMEZONE)->startOfDay();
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
     * Not limited by canViewSetupCounts, because the attendance tiles also use the section count.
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
     * Determine whether the signed-in user should see school-wide daily attendance tiles.
     */
    #[Computed]
    public function canViewAttendanceTiles(): bool
    {
        return auth()->user()?->can('manage', AttendanceSession::class) ?? false;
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
     * Render the admin dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.admin');
    }
}
