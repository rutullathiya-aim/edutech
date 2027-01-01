<?php

namespace App\Queries;

use App\Enums\AttendanceStatus;
use App\Enums\StudentStatus;
use App\Models\AttendanceRecord;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\FeeReceipt;
use App\Models\Guardian;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * School-scoped read queries for the Parent Portal (linked children, attendance, and fee ledger).
 *
 * @phpstan-type ParentChildSnapshot array{
 *     student: Student,
 *     enrollment: Enrollment|null,
 *     academic_year_name: string|null,
 *     class_section_label: string|null,
 *     roll_number: int|null,
 *     class_teacher_name: string|null,
 *     attendance: array{
 *         total_marked: int,
 *         present: int,
 *         absent: int,
 *         late: int,
 *         half_day: int,
 *         leave: int,
 *         percentage: float|null,
 *         recent_records: Collection<int, AttendanceRecord>,
 *     },
 *     fees: array{
 *         gross_paise: int,
 *         concession_paise: int,
 *         billed_paise: int,
 *         paid_paise: int,
 *         due_paise: int,
 *         charges: Collection<int, FeeCharge>,
 *         receipts: Collection<int, FeeReceipt>,
 *     },
 * }
 */
final readonly class ParentPortalQuery
{
    /**
     * Resolve all linked children (Active, Left, PassedOut) for the user inside the given school.
     *
     * @return Collection<int, Student>
     */
    public function childrenForUser(string $schoolId, User $user): Collection
    {
        if (! Str::isUlid($schoolId)) {
            return collect();
        }

        $guardianId = $this->resolveGuardianId($schoolId, $user);

        if ($guardianId === null) {
            return collect();
        }

        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->select([
                'students.id',
                'students.school_id',
                'students.admission_no',
                'students.name',
                'students.status',
            ])
            ->where('students.school_id', $schoolId)
            ->whereExists(static function (QueryBuilder $query) use ($schoolId, $guardianId): void {
                $query->selectRaw('1')
                    ->from('student_guardian')
                    ->where('student_guardian.school_id', $schoolId)
                    ->where('student_guardian.guardian_id', $guardianId)
                    ->whereColumn('student_guardian.student_id', 'students.id');
            })
            ->with([
                'enrollments' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->select([
                            'id',
                            'school_id',
                            'student_id',
                            'academic_year_id',
                            'section_id',
                            'roll_number',
                            'status',
                            'enrolled_on',
                        ])
                        ->where('school_id', $schoolId)
                        ->with([
                            'academicYear' => static function ($yearQuery) use ($schoolId): void {
                                $yearQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'closed_at']);
                            },
                            'section' => static function ($sectionQuery) use ($schoolId): void {
                                $sectionQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'class_id', 'academic_year_id', 'name']);
                            },
                            'section.schoolClass' => static function ($classQuery) use ($schoolId): void {
                                $classQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'name', 'sort_order']);
                            },
                        ]);
                },
            ])
            ->orderByRaw('CASE WHEN students.status = ? THEN 0 ELSE 1 END', [StudentStatus::Active->value])
            ->orderBy('students.name')
            ->orderBy('students.id')
            ->get();
    }

    /**
     * Load the portal snapshot (enrollment, attendance summary, fee ledger) for one verified linked child.
     *
     * @return ParentChildSnapshot|null
     */
    public function childPortalSnapshot(string $schoolId, User $user, string $studentId): ?array
    {
        if (! Str::isUlid($schoolId) || ! Str::isUlid($studentId)) {
            return null;
        }

        $guardianId = $this->resolveGuardianId($schoolId, $user);

        if ($guardianId === null) {
            return null;
        }

        $student = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->select([
                'students.id',
                'students.school_id',
                'students.admission_no',
                'students.admission_date',
                'students.name',
                'students.status',
            ])
            ->where('students.school_id', $schoolId)
            ->where('students.id', $studentId)
            ->whereExists(static function (QueryBuilder $query) use ($schoolId, $guardianId): void {
                $query->selectRaw('1')
                    ->from('student_guardian')
                    ->where('student_guardian.school_id', $schoolId)
                    ->where('student_guardian.guardian_id', $guardianId)
                    ->whereColumn('student_guardian.student_id', 'students.id');
            })
            ->with([
                'enrollments' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->select([
                            'id',
                            'school_id',
                            'student_id',
                            'academic_year_id',
                            'section_id',
                            'roll_number',
                            'status',
                            'enrolled_on',
                            'left_on',
                        ])
                        ->where('school_id', $schoolId)
                        ->with([
                            'academicYear' => static function ($yearQuery) use ($schoolId): void {
                                $yearQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'closed_at']);
                            },
                            'section' => static function ($sectionQuery) use ($schoolId): void {
                                $sectionQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'class_id', 'academic_year_id', 'name', 'class_teacher_user_id']);
                            },
                            'section.schoolClass' => static function ($classQuery) use ($schoolId): void {
                                $classQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'name', 'sort_order']);
                            },
                            'section.classTeacher:id,name',
                        ]);
                },
            ])
            ->first();

        if (! $student instanceof Student) {
            return null;
        }

        $enrollment = $this->resolvePrimaryEnrollment($student);

        if (! $enrollment instanceof Enrollment) {
            return [
                'student' => $student,
                'enrollment' => null,
                'academic_year_name' => null,
                'class_section_label' => null,
                'roll_number' => null,
                'class_teacher_name' => null,
                'attendance' => [
                    'total_marked' => 0,
                    'present' => 0,
                    'absent' => 0,
                    'late' => 0,
                    'half_day' => 0,
                    'leave' => 0,
                    'percentage' => null,
                    'recent_records' => collect(),
                ],
                'fees' => [
                    'gross_paise' => 0,
                    'concession_paise' => 0,
                    'billed_paise' => 0,
                    'paid_paise' => 0,
                    'due_paise' => 0,
                    'charges' => collect(),
                    'receipts' => collect(),
                ],
            ];
        }

        return [
            'student' => $student,
            'enrollment' => $enrollment,
            'academic_year_name' => $enrollment->academicYear->name,
            'class_section_label' => $enrollment->section->schoolClass->name.' – '.$enrollment->section->name,
            'roll_number' => $enrollment->roll_number,
            'class_teacher_name' => $enrollment->section->classTeacher?->name,
            'attendance' => $this->loadAttendanceSummary($schoolId, $enrollment->id),
            'fees' => $this->loadFeeSummary($schoolId, $enrollment->id),
        ];
    }

    /**
     * Resolve the student's current-year enrollment or, when absent, their most recent enrollment.
     */
    public function resolvePrimaryEnrollment(Student $student): ?Enrollment
    {
        $enrollment = $student->enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0')
                .$row->academicYear->starts_on->format('Y-m-d')
                .$row->enrolled_on->format('Y-m-d')
                .$row->id)
            ->first();

        return $enrollment instanceof Enrollment ? $enrollment : null;
    }

    /**
     * Determine whether the given fee receipt belongs to a student linked to the user's guardian profile in this school.
     */
    public function receiptBelongsToUser(string $schoolId, User $user, FeeReceipt $receipt): bool
    {
        if (! Str::isUlid($schoolId) || $receipt->school_id !== $schoolId) {
            return false;
        }

        return Enrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('enrollments.school_id', $schoolId)
            ->where('enrollments.id', $receipt->enrollment_id)
            ->whereExists(static function (QueryBuilder $query) use ($schoolId, $user): void {
                $query->selectRaw('1')
                    ->from('student_guardian')
                    ->join('guardians', static function (JoinClause $join) use ($schoolId, $user): void {
                        $join->on('guardians.id', '=', 'student_guardian.guardian_id')
                            ->where('guardians.school_id', '=', $schoolId)
                            ->where('guardians.user_id', '=', $user->id);
                    })
                    ->where('student_guardian.school_id', $schoolId)
                    ->whereColumn('student_guardian.student_id', 'enrollments.student_id');
            })
            ->exists();
    }

    /**
     * Look up the claimed Guardian ID belonging to the user in the given school.
     */
    private function resolveGuardianId(string $schoolId, User $user): ?string
    {
        $guardianId = Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->value('id');

        return is_string($guardianId) && $guardianId !== '' ? $guardianId : null;
    }

    /**
     * Compute aggregate attendance counts and fetch recent marked records for an enrollment.
     *
     * @return array{
     *     total_marked: int,
     *     present: int,
     *     absent: int,
     *     late: int,
     *     half_day: int,
     *     leave: int,
     *     percentage: float|null,
     *     recent_records: Collection<int, AttendanceRecord>,
     * }
     */
    private function loadAttendanceSummary(string $schoolId, string $enrollmentId): array
    {
        /** @var object{total_marked: mixed, present_count: mixed, absent_count: mixed, late_count: mixed, half_day_count: mixed, leave_count: mixed}|null $agg */
        $agg = DB::table('attendance_records')
            ->where('school_id', $schoolId)
            ->where('enrollment_id', $enrollmentId)
            ->selectRaw('COUNT(*) as total_marked')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as present_count', [AttendanceStatus::Present->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as absent_count', [AttendanceStatus::Absent->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as late_count', [AttendanceStatus::Late->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as half_day_count', [AttendanceStatus::HalfDay->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as leave_count', [AttendanceStatus::Leave->value])
            ->first();

        $totalMarked = $agg !== null && is_numeric($agg->total_marked) ? (int) $agg->total_marked : 0;
        $present = $agg !== null && is_numeric($agg->present_count) ? (int) $agg->present_count : 0;
        $absent = $agg !== null && is_numeric($agg->absent_count) ? (int) $agg->absent_count : 0;
        $late = $agg !== null && is_numeric($agg->late_count) ? (int) $agg->late_count : 0;
        $halfDay = $agg !== null && is_numeric($agg->half_day_count) ? (int) $agg->half_day_count : 0;
        $leave = $agg !== null && is_numeric($agg->leave_count) ? (int) $agg->leave_count : 0;

        $recentRecords = $totalMarked > 0
            ? AttendanceRecord::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('enrollment_id', $enrollmentId)
                ->select(['id', 'school_id', 'enrollment_id', 'date', 'status'])
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit(10)
                ->get()
            : collect();

        return [
            'total_marked' => $totalMarked,
            'present' => $present,
            'absent' => $absent,
            'late' => $late,
            'half_day' => $halfDay,
            'leave' => $leave,
            'percentage' => AttendanceStatus::weightedPercentage($present, $absent, $late, $halfDay, $leave),
            'recent_records' => $recentRecords,
        ];
    }

    /**
     * Load active fee charges, balance totals, and non-internal receipt rows for an enrollment.
     *
     * @return array{
     *     gross_paise: int,
     *     concession_paise: int,
     *     billed_paise: int,
     *     paid_paise: int,
     *     due_paise: int,
     *     charges: Collection<int, FeeCharge>,
     *     receipts: Collection<int, FeeReceipt>,
     * }
     */
    private function loadFeeSummary(string $schoolId, string $enrollmentId): array
    {
        /** @var Collection<int, FeeCharge> $charges */
        $charges = FeeCharge::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('enrollment_id', $enrollmentId)
            ->notCancelled()
            ->select([
                'id',
                'school_id',
                'academic_year_id',
                'enrollment_id',
                'fee_head_id',
                'fee_installment_id',
                'kind',
                'amount_paise',
                'concession_paise',
                'paid_paise',
                'due_date',
                'description',
                'cancelled_at',
            ])
            ->with([
                'feeHead' => static function ($headQuery) use ($schoolId): void {
                    $headQuery->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->select(['id', 'school_id', 'name', 'code', 'sort_order']);
                },
                'installment' => static function ($installmentQuery) use ($schoolId): void {
                    $installmentQuery->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->select(['id', 'school_id', 'name', 'sort_order', 'due_date']);
                },
            ])
            ->get()
            ->sortBy(static function (FeeCharge $charge): string {
                $installmentOrder = $charge->installment !== null
                    ? sprintf('0-%05d-%s', $charge->installment->sort_order, $charge->installment->due_date->toDateString())
                    : '1-99999-'.$charge->due_date->toDateString();

                return sprintf('%s-%05d-%s', $installmentOrder, $charge->feeHead->sort_order, $charge->feeHead->name);
            })
            ->values();

        $grossPaise = 0;
        $concessionPaise = 0;
        $billedPaise = 0;
        $paidPaise = 0;
        $duePaise = 0;

        foreach ($charges as $charge) {
            $grossPaise += $charge->amount_paise;
            $concessionPaise += $charge->concession_paise;
            $billedPaise += $charge->netAmountPaise();
            $paidPaise += $charge->paid_paise;
            $duePaise += $charge->owedPaise();
        }

        /** @var Collection<int, FeeReceipt> $receipts */
        $receipts = FeeReceipt::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('enrollment_id', $enrollmentId)
            ->select([
                'id',
                'school_id',
                'academic_year_id',
                'enrollment_id',
                'receipt_number',
                'receipt_number_formatted',
                'paid_on',
                'amount_paise',
                'payment_mode',
                'reference',
                'cancelled_at',
            ])
            ->orderByDesc('paid_on')
            ->orderByDesc('receipt_number')
            ->get();

        return [
            'gross_paise' => $grossPaise,
            'concession_paise' => $concessionPaise,
            'billed_paise' => $billedPaise,
            'paid_paise' => $paidPaise,
            'due_paise' => $duePaise,
            'charges' => $charges,
            'receipts' => $receipts,
        ];
    }
}
