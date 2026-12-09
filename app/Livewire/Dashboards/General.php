<?php

namespace App\Livewire\Dashboards;

use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * The general dashboard: shows each section the user's permissions allow.
 *
 * Members without a school role see it directly, and the role dashboards that are not
 * built yet show it inside them, so every role keeps what it saw before they existed.
 * The school-wide attendance tiles are only in the admin dashboard, because only Owners
 * and Admins hold the permissions they need.
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canViewSetupCounts
 * @property-read array{active_classes: int, current_year_sections: int, active_subjects: int, current_year_students: int} $setupStats
 * @property-read bool $canViewTeacherMarkToday
 * @property-read bool $canViewFeeTiles
 * @property-read array{today_paise: int, today_count: int, month_paise: int, month_count: int, outstanding_paise: int, overdue_installments_count: int, day_book_url: string, month_book_url: string, defaulters_url: string} $feeOverview
 * @property-read Collection<int, array{section: Section, label: string, session: AttendanceSession|null, percentage: float|null, mark_url: string}> $teacherTodaySections
 */
class General extends Component
{
    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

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
        if (! $this->canViewSetupCounts) {
            return [
                'active_classes' => 0,
                'current_year_sections' => 0,
                'active_subjects' => 0,
                'current_year_students' => 0,
            ];
        }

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
     * Determine whether the signed-in user should see the Teacher "Mark today" card.
     */
    #[Computed]
    public function canViewTeacherMarkToday(): bool
    {
        return auth()->user()?->can('viewAny', AttendanceSession::class) ?? false;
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
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->where('sections.academic_year_id', $currentAcademicYear->id)
            ->where('sections.class_teacher_user_id', auth()->id())
            ->select('sections.*')
            ->with([
                'schoolClass:id,name,sort_order',
                'attendanceSessions' => static function ($query) use ($todayStr): void {
                    $query->where('date', $todayStr);
                },
            ])
            ->orderBy('classes.sort_order')
            ->orderBy('classes.name')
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
                'label' => $section->schoolClass->name.' – '.$section->name,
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
     * Render the general dashboard view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.general');
    }
}
