<?php

namespace App\Livewire\Students\Show;

use App\Enums\AttendanceStatus;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Overview tab displaying personal, address/schooling, sensitive statutory details, admission documents, and attendance summary.
 *
 * @property-read School $school
 * @property-read Student $student
 * @property-read bool $canViewSensitive
 * @property-read bool $canViewAttendance
 * @property-read array{academic_year_name: string|null, totals: array{present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int}, percentage: float|null, below_threshold: bool, months: list<array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int, percentage: float|null, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}>} $attendanceSummary
 */
class Overview extends Component
{
    #[Locked]
    public string $studentId = '';

    private ?Student $resolvedStudent = null;

    /**
     * Re-authorize viewing access on every Livewire request once bound.
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        if ($this->studentId !== '') {
            if (! Str::isUlid($this->studentId)) {
                abort(404);
            }

            $this->authorize('view', $this->student);
        }
    }

    /**
     * Mount the overview tab, reusing the parent's loaded Student to avoid duplicate queries on first paint.
     */
    public function mount(Student $student): void
    {
        if ($student->school_id !== $this->school->id) {
            abort(404);
        }

        $this->authorize('view', $student);

        $this->studentId = $student->id;
        $this->resolvedStudent = $student;
        unset($this->student);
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
     * Load the student profile, selecting sensitive attributes only when permitted by policy.
     */
    #[Computed]
    public function student(): Student
    {
        if ($this->resolvedStudent instanceof Student && $this->resolvedStudent->id === $this->studentId) {
            return $this->resolvedStudent;
        }

        $schoolId = $this->school->id;

        $selectColumns = [
            'id',
            'school_id',
            'admission_no',
            'admission_date',
            'name',
            'date_of_birth',
            'gender',
            'nationality',
            'mother_tongue',
            'blood_group',
            'address_line',
            'city',
            'state',
            'pincode',
            'previous_school',
            'previous_tc_no',
            'photo_path',
            'documents_received',
            'status',
            'consent_recorded_at',
            'consent_recorded_by',
            'created_at',
            'updated_at',
        ];

        if ($this->canViewSensitive) {
            $selectColumns = array_merge($selectColumns, Student::VIEW_SENSITIVE_FIELDS);
        }

        return $this->resolvedStudent = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->select($selectColumns)
            ->with([
                'consentRecordedBy:id,name',
                'enrollments' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->with('academicYear:id,school_id,name,starts_on,is_current');
                },
            ])
            ->findOrFail($this->studentId);
    }

    /**
     * Determine whether the signed-in user may view sensitive fields on this student.
     */
    #[Computed]
    public function canViewSensitive(): bool
    {
        return auth()->user()?->can('viewSensitive', Student::class) ?? false;
    }

    /**
     * Determine whether the signed-in user can view student attendance records.
     */
    #[Computed]
    public function canViewAttendance(): bool
    {
        return auth()->user()?->can('viewAny', AttendanceSession::class) ?? false;
    }

    /**
     * Summarize the student's current-year attendance counts, weighted percentage, monthly breakdown, and missed dates.
     *
     * @return array{academic_year_name: string|null, totals: array{present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int}, percentage: float|null, below_threshold: bool, months: list<array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int, percentage: float|null, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}>}
     */
    #[Computed]
    public function attendanceSummary(): array
    {
        $empty = [
            'academic_year_name' => null,
            'totals' => [
                'present' => 0,
                'absent' => 0,
                'late' => 0,
                'half_day' => 0,
                'leave' => 0,
                'days_marked' => 0,
            ],
            'percentage' => null,
            'below_threshold' => false,
            'months' => [],
        ];

        if (! $this->canViewAttendance) {
            return $empty;
        }

        /** @var Enrollment|null $targetEnrollment */
        $targetEnrollment = $this->student->enrollments
            ->sortByDesc(static fn (Enrollment $row): string => $row->recencySortKey())
            ->first();

        if (! $targetEnrollment instanceof Enrollment) {
            return $empty;
        }

        $records = AttendanceRecord::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('enrollment_id', $targetEnrollment->id)
            ->orderBy('date')
            ->get(['id', 'date', 'status', 'remark']);

        $yearCounts = [
            'present' => 0,
            'absent' => 0,
            'late' => 0,
            'half_day' => 0,
            'leave' => 0,
        ];

        /** @var array<string, array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}> $groupedMonths */
        $groupedMonths = [];

        foreach ($records as $record) {
            $status = $record->status;
            $statusKey = $status->value;
            $yearCounts[$statusKey]++;

            $monthKey = $record->date->format('Y-m');

            if (! isset($groupedMonths[$monthKey])) {
                $groupedMonths[$monthKey] = [
                    'month_key' => $monthKey,
                    'month_label' => $record->date->format('F Y'),
                    'present' => 0,
                    'absent' => 0,
                    'late' => 0,
                    'half_day' => 0,
                    'leave' => 0,
                    'missed_dates' => [],
                ];
            }

            $groupedMonths[$monthKey][$statusKey]++;

            if (in_array($status, [AttendanceStatus::Absent, AttendanceStatus::HalfDay, AttendanceStatus::Leave], true)) {
                $groupedMonths[$monthKey]['missed_dates'][] = [
                    'date' => $record->date->format('d/m/Y'),
                    'status_label' => $status->label(),
                    'short_label' => $status->shortLabel(),
                    'status_value' => $status->value,
                    'remark' => $record->remark,
                ];
            }
        }

        $daysMarked = $records->count();
        $yearPercentage = AttendanceStatus::weightedPercentage(
            $yearCounts['present'],
            $yearCounts['absent'],
            $yearCounts['late'],
            $yearCounts['half_day'],
            $yearCounts['leave'],
        );

        /** @var list<array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int, percentage: float|null, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}> $months */
        $months = [];

        foreach ($groupedMonths as $month) {
            $monthDaysMarked = $month['present'] + $month['absent'] + $month['late'] + $month['half_day'] + $month['leave'];
            $months[] = [
                'month_key' => $month['month_key'],
                'month_label' => $month['month_label'],
                'present' => $month['present'],
                'absent' => $month['absent'],
                'late' => $month['late'],
                'half_day' => $month['half_day'],
                'leave' => $month['leave'],
                'days_marked' => $monthDaysMarked,
                'percentage' => AttendanceStatus::weightedPercentage(
                    $month['present'],
                    $month['absent'],
                    $month['late'],
                    $month['half_day'],
                    $month['leave'],
                ),
                'missed_dates' => $month['missed_dates'],
            ];
        }

        return [
            'academic_year_name' => $targetEnrollment->academicYear->name,
            'totals' => [
                ...$yearCounts,
                'days_marked' => $daysMarked,
            ],
            'percentage' => $yearPercentage,
            'below_threshold' => $yearPercentage !== null && $yearPercentage < $this->school->attendanceMinimumPercentage(),
            'months' => $months,
        ];
    }

    /**
     * Render the overview tab view.
     */
    public function render(): View
    {
        return view('livewire.students.show.overview');
    }
}
