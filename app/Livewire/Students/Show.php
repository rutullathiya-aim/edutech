<?php

namespace App\Livewire\Students;

use App\Enums\AttendanceStatus;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\Student;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read School $school
 * @property-read Student $student
 * @property-read bool $canManage
 * @property-read bool $canViewSensitive
 * @property-read bool $canViewAttendance
 * @property-read array{academic_year_name: string|null, totals: array{present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int}, percentage: float|null, below_threshold: bool, months: list<array{month_key: string, month_label: string, present: int, absent: int, late: int, half_day: int, leave: int, days_marked: int, percentage: float|null, missed_dates: list<array{date: string, status_label: string, short_label: string, status_value: string, remark: string|null}>}>} $attendanceSummary
 */
#[Title('Student profile')]
class Show extends Component
{
    use InteractsWithStudentScreens;

    #[Locked]
    public string $studentId;

    public string $activeTab = 'profile';

    /**
     * Authorize viewing the student record and store only the locked primary key on component state.
     */
    public function mount(Student $student): void
    {
        $this->authorize('view', $student);

        $this->studentId = $student->id;
    }

    /**
     * Switch the active profile tab between Profile, Guardians, and Enrollment history.
     */
    public function setTab(string $tab): void
    {
        $this->activeTab = in_array($tab, ['profile', 'guardians', 'history'], true) ? $tab : 'profile';
    }

    /**
     * Determine whether the signed-in user may edit this student record.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('update', $this->student) ?? false;
    }

    /**
     * Determine whether the signed-in user may view sensitive fields on this student.
     */
    #[Computed]
    public function canViewSensitive(): bool
    {
        return auth()->user()?->can('viewSensitive', $this->student) ?? false;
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
     * Summarize the student's current-year attendance counts, weighted percentage, monthly percentages, and absences.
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
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();

        if (! $targetEnrollment instanceof Enrollment) {
            return $empty;
        }

        $records = AttendanceRecord::query()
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
            'below_threshold' => $yearPercentage !== null && $yearPercentage < AttendanceStatus::MINIMUM_PERCENTAGE,
            'months' => $months,
        ];
    }

    /**
     * Load the student profile selecting sensitive columns only when permitted by policy.
     */
    #[Computed]
    public function student(): Student
    {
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
            'status',
            'consent_recorded_at',
            'consent_recorded_by',
            'created_at',
            'updated_at',
        ];

        if (auth()->user()?->can('viewSensitive', Student::class) ?? false) {
            $selectColumns = array_merge($selectColumns, Student::VIEW_SENSITIVE_FIELDS);
        }

        return Student::query()
            ->select($selectColumns)
            ->with([
                'consentRecordedBy:id,name',
                'enrollments' => static function ($query): void {
                    $query->with([
                        'academicYear:id,school_id,name,starts_on,ends_on,is_current',
                        'section:id,school_id,grade_id,academic_year_id,name',
                        'section.grade:id,school_id,name,sort_order',
                    ]);
                },
                'studentGuardians' => static function ($query): void {
                    $query->orderByDesc('is_primary')
                        ->with([
                            'guardian:id,school_id,name,mobile,email,occupation',
                            'guardian.studentGuardians' => static function ($siblingLinkQuery): void {
                                $siblingLinkQuery->with([
                                    'student:id,school_id,admission_no,name',
                                    'student.enrollments' => static function ($siblingEnrollmentQuery): void {
                                        $siblingEnrollmentQuery->with([
                                            'academicYear:id,school_id,is_current,starts_on',
                                            'section:id,school_id,grade_id,academic_year_id,name',
                                            'section.grade:id,school_id,name',
                                        ]);
                                    },
                                ]);
                            },
                        ]);
                },
            ])
            ->findOrFail($this->studentId);
    }

    /**
     * Render the student profile view.
     */
    public function render(): View
    {
        return view('livewire.students.show');
    }
}
