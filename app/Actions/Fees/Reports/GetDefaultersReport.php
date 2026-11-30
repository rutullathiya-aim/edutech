<?php

namespace App\Actions\Fees\Reports;

use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\FeeInstallment;
use App\Models\Grade;
use App\Models\School;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class GetDefaultersReport
{
    /**
     * List students with unpaid non-cancelled fee charges due on or before the selected date.
     *
     * Guardian phone numbers are queried and returned strictly when the actor holds students.view_sensitive.
     *
     * @return array{
     *     academic_year_name: string,
     *     as_of_date: string,
     *     can_view_guardian_phone: bool,
     *     defaulters_count: int,
     *     total_outstanding_paise: int,
     *     rows: list<array{
     *         enrollment_id: string,
     *         student_id: string,
     *         admission_no: string,
     *         student_name: string,
     *         grade_id: string,
     *         grade_name: string,
     *         grade_sort_order: int,
     *         section_id: string,
     *         section_name: string,
     *         guardian_name: string|null,
     *         guardian_mobile: string|null,
     *         charge_count: int,
     *         earliest_due_date: string,
     *         days_overdue: int,
     *         demanded_paise: int,
     *         concession_paise: int,
     *         paid_paise: int,
     *         outstanding_paise: int,
     *         due_items_label: string,
     *     }>,
     * }
     */
    public function handle(
        User $actor,
        AcademicYear $academicYear,
        CarbonInterface|string $asOfDate,
        ?Grade $grade = null,
        ?Section $section = null,
        ?FeeInstallment $installment = null,
    ): array {
        $school = CurrentSchool::getOrFail();

        $this->assertTenantModels($school->id, $academicYear, $grade, $section, $installment);
        Gate::forUser($actor)->authorize('viewAny', FeeCharge::class);

        $asOf = $this->parseAsOfDate($school, $asOfDate);
        $asOfStr = $asOf->toDateString();
        $canViewGuardianPhone = Gate::forUser($actor)->allows('viewSensitive', Student::class);

        $selectColumns = [
            'fee_charges.enrollment_id',
            'fee_charges.amount_paise',
            'fee_charges.concession_paise',
            'fee_charges.paid_paise',
            'fee_charges.due_date',
            'fee_heads.name as fee_head_name',
            'fee_installments.name as installment_name',
            'students.id as student_id',
            'students.admission_no',
            'students.name as student_name',
            'grades.id as grade_id',
            'grades.name as grade_name',
            'grades.sort_order as grade_sort_order',
            'sections.id as section_id',
            'sections.name as section_name',
            'guardians.name as guardian_name',
        ];

        if ($canViewGuardianPhone) {
            $selectColumns[] = 'guardians.mobile as guardian_mobile';
        }

        $charges = DB::table('fee_charges')
            ->join('enrollments', 'enrollments.id', '=', 'fee_charges.enrollment_id')
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('grades', 'grades.id', '=', 'sections.grade_id')
            ->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
            ->leftJoin('fee_installments', 'fee_installments.id', '=', 'fee_charges.fee_installment_id')
            ->leftJoin('student_guardian', static function ($join) use ($school): void {
                $join->on('student_guardian.student_id', '=', 'students.id')
                    ->where('student_guardian.school_id', '=', $school->id)
                    ->where('student_guardian.is_primary', '=', 1);
            })
            ->leftJoin('guardians', 'guardians.id', '=', 'student_guardian.guardian_id')
            ->where('fee_charges.school_id', $school->id)
            ->where('fee_charges.academic_year_id', $academicYear->id)
            ->whereNull('fee_charges.cancelled_at')
            ->where('fee_charges.due_date', '<=', $asOfStr)
            ->whereRaw('(fee_charges.amount_paise - fee_charges.concession_paise - fee_charges.paid_paise) > 0')
            ->when($grade instanceof Grade, static function ($query) use ($grade): void {
                $query->where('sections.grade_id', $grade->id);
            })
            ->when($section instanceof Section, static function ($query) use ($section): void {
                $query->where('enrollments.section_id', $section->id);
            })
            ->when($installment instanceof FeeInstallment, static function ($query) use ($installment): void {
                $query->where('fee_charges.fee_installment_id', $installment->id);
            })
            ->orderBy('fee_charges.due_date')
            ->orderBy('fee_heads.sort_order')
            ->select($selectColumns)
            ->get();

        /**
         * @var array<string, array{
         *     enrollment_id: string,
         *     student_id: string,
         *     admission_no: string,
         *     student_name: string,
         *     grade_id: string,
         *     grade_name: string,
         *     grade_sort_order: int,
         *     section_id: string,
         *     section_name: string,
         *     guardian_name: string|null,
         *     guardian_mobile: string|null,
         *     charge_count: int,
         *     earliest_due_date: string,
         *     demanded_paise: int,
         *     concession_paise: int,
         *     paid_paise: int,
         *     outstanding_paise: int,
         *     item_labels: array<string, bool>,
         * }> $byEnrollment
         */
        $byEnrollment = [];
        $totalOutstandingPaise = 0;

        foreach ($charges as $charge) {
            $enrollmentId = (string) $charge->enrollment_id;
            $amountPaise = (int) $charge->amount_paise;
            $concessionPaise = (int) $charge->concession_paise;
            $paidPaise = (int) $charge->paid_paise;
            $owedPaise = $amountPaise - $concessionPaise - $paidPaise;
            $dueDateStr = substr((string) $charge->due_date, 0, 10);

            if (! isset($byEnrollment[$enrollmentId])) {
                $byEnrollment[$enrollmentId] = [
                    'enrollment_id' => $enrollmentId,
                    'student_id' => (string) $charge->student_id,
                    'admission_no' => (string) $charge->admission_no,
                    'student_name' => (string) $charge->student_name,
                    'grade_id' => (string) $charge->grade_id,
                    'grade_name' => (string) $charge->grade_name,
                    'grade_sort_order' => (int) $charge->grade_sort_order,
                    'section_id' => (string) $charge->section_id,
                    'section_name' => (string) $charge->section_name,
                    'guardian_name' => $charge->guardian_name !== null ? (string) $charge->guardian_name : null,
                    'guardian_mobile' => $canViewGuardianPhone && isset($charge->guardian_mobile)
                        ? (string) $charge->guardian_mobile
                        : null,
                    'charge_count' => 0,
                    'earliest_due_date' => $dueDateStr,
                    'demanded_paise' => 0,
                    'concession_paise' => 0,
                    'paid_paise' => 0,
                    'outstanding_paise' => 0,
                    'item_labels' => [],
                ];
            }

            $byEnrollment[$enrollmentId]['charge_count']++;
            $byEnrollment[$enrollmentId]['demanded_paise'] += $amountPaise;
            $byEnrollment[$enrollmentId]['concession_paise'] += $concessionPaise;
            $byEnrollment[$enrollmentId]['paid_paise'] += $paidPaise;
            $byEnrollment[$enrollmentId]['outstanding_paise'] += $owedPaise;

            if ($dueDateStr < $byEnrollment[$enrollmentId]['earliest_due_date']) {
                $byEnrollment[$enrollmentId]['earliest_due_date'] = $dueDateStr;
            }

            $itemLabel = $charge->installment_name !== null
                ? (string) $charge->installment_name
                : (string) $charge->fee_head_name;
            $byEnrollment[$enrollmentId]['item_labels'][$itemLabel] = true;

            $totalOutstandingPaise += $owedPaise;
        }

        $timezone = $asOf->getTimezone();
        $rows = [];

        foreach ($byEnrollment as $entry) {
            $earliestDue = CarbonImmutable::createFromFormat('!Y-m-d', $entry['earliest_due_date'], $timezone);
            $daysOverdue = $earliestDue instanceof CarbonImmutable && $asOf->greaterThan($earliestDue)
                ? (int) $earliestDue->diffInDays($asOf)
                : 0;

            $rows[] = [
                'enrollment_id' => $entry['enrollment_id'],
                'student_id' => $entry['student_id'],
                'admission_no' => $entry['admission_no'],
                'student_name' => $entry['student_name'],
                'grade_id' => $entry['grade_id'],
                'grade_name' => $entry['grade_name'],
                'grade_sort_order' => $entry['grade_sort_order'],
                'section_id' => $entry['section_id'],
                'section_name' => $entry['section_name'],
                'guardian_name' => $entry['guardian_name'],
                'guardian_mobile' => $entry['guardian_mobile'],
                'charge_count' => $entry['charge_count'],
                'earliest_due_date' => $entry['earliest_due_date'],
                'days_overdue' => $daysOverdue,
                'demanded_paise' => $entry['demanded_paise'],
                'concession_paise' => $entry['concession_paise'],
                'paid_paise' => $entry['paid_paise'],
                'outstanding_paise' => $entry['outstanding_paise'],
                'due_items_label' => implode(', ', array_keys($entry['item_labels'])),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $byOutstanding = $b['outstanding_paise'] <=> $a['outstanding_paise'];

            if ($byOutstanding !== 0) {
                return $byOutstanding;
            }

            $byDue = strcmp($a['earliest_due_date'], $b['earliest_due_date']);

            if ($byDue !== 0) {
                return $byDue;
            }

            $byGrade = $a['grade_sort_order'] <=> $b['grade_sort_order'];

            return $byGrade !== 0 ? $byGrade : strcmp($a['student_name'], $b['student_name']);
        });

        return [
            'academic_year_name' => $academicYear->name,
            'as_of_date' => $asOfStr,
            'can_view_guardian_phone' => $canViewGuardianPhone,
            'defaulters_count' => count($rows),
            'total_outstanding_paise' => $totalOutstandingPaise,
            'rows' => $rows,
        ];
    }

    /**
     * Validate tenant ownership and filter compatibility across optional scope models.
     */
    private function assertTenantModels(
        string $schoolId,
        AcademicYear $academicYear,
        ?Grade $grade,
        ?Section $section,
        ?FeeInstallment $installment,
    ): void {
        if ($academicYear->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(AcademicYear::class, [$academicYear->id]);
        }

        if ($grade instanceof Grade && $grade->school_id !== $schoolId) {
            throw (new ModelNotFoundException)->setModel(Grade::class, [$grade->id]);
        }

        if ($section instanceof Section) {
            if ($section->school_id !== $schoolId) {
                throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
            }

            if ($section->academic_year_id !== $academicYear->id) {
                throw ValidationException::withMessages([
                    'section_id' => __('Selected section does not belong to this academic year.'),
                ]);
            }

            if ($grade instanceof Grade && $section->grade_id !== $grade->id) {
                throw ValidationException::withMessages([
                    'section_id' => __('Selected section does not belong to the chosen grade.'),
                ]);
            }
        }

        if ($installment instanceof FeeInstallment) {
            if ($installment->school_id !== $schoolId) {
                throw (new ModelNotFoundException)->setModel(FeeInstallment::class, [$installment->id]);
            }

            if ($installment->academic_year_id !== $academicYear->id) {
                throw ValidationException::withMessages([
                    'fee_installment_id' => __('Selected instalment does not belong to this academic year.'),
                ]);
            }
        }
    }

    /**
     * Parse as-of date strictly in the school's timezone.
     */
    private function parseAsOfDate(School $school, CarbonInterface|string $asOfDate): CarbonImmutable
    {
        $rawDate = $asOfDate instanceof CarbonInterface ? $asOfDate->toDateString() : trim($asOfDate);

        Validator::make(
            ['as_of_date' => $rawDate],
            ['as_of_date' => ['required', 'date_format:Y-m-d']],
            ['as_of_date.date_format' => __('As-of date must be in YYYY-MM-DD format.')],
        )->validate();

        $timezone = $school->timezone !== '' ? $school->timezone : 'Asia/Kolkata';
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate, $timezone);

        if (! $parsed instanceof CarbonImmutable || $parsed->toDateString() !== $rawDate) {
            throw ValidationException::withMessages([
                'as_of_date' => __('Please choose a valid as-of date.'),
            ]);
        }

        return $parsed;
    }
}
