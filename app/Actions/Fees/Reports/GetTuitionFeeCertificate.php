<?php

namespace App\Actions\Fees\Reports;

use App\Enums\FeeHeadCategory;
use App\Enums\GuardianRelationship;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Work out the tuition fee a student's family paid in one financial year (April to March), for the certificate
 * parents give their employer or tax filing.
 *
 * Only fee heads in the Tuition category count: admission, development, transport and other heads are left out, as
 * income-tax rules allow a deduction for tuition fees only. The money is what non-cancelled receipts dated in the
 * financial year paid towards tuition, across all of the student's enrollments, less tuition refunded in that year.
 */
class GetTuitionFeeCertificate
{
    /**
     * Earliest financial year a certificate can be asked for.
     */
    public const int FIRST_FINANCIAL_YEAR = 2000;

    /**
     * Build the certificate for the financial year that starts on 1 April of the given year.
     *
     * @return array{
     *     financial_year_label: string,
     *     period_start: string,
     *     period_end: string,
     *     student_name: string,
     *     admission_no: string,
     *     guardian_name: string|null,
     *     guardian_relationship: string|null,
     *     classes: list<string>,
     *     receipts: list<array{receipt_number_formatted: string, paid_on: string, tuition_paise: int}>,
     *     refunds: list<array{refund_number_formatted: string, refunded_on: string, tuition_paise: int}>,
     *     total_paid_paise: int,
     *     total_refunded_paise: int,
     *     net_paise: int,
     * }
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Student $student, int $financialYearStart): array
    {
        $school = CurrentSchool::getOrFail();

        if ($student->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Student::class, [$student->id]);
        }

        Gate::forUser($actor)->authorize('viewAny', FeeReceipt::class);

        if ($financialYearStart < self::FIRST_FINANCIAL_YEAR || $financialYearStart > self::financialYearStartOn($school->today())) {
            throw ValidationException::withMessages([
                'financial_year' => __('Choose a financial year that has started.'),
            ]);
        }

        $periodStart = CarbonImmutable::create($financialYearStart, 4, 1);
        $periodEndNext = $periodStart->addYear();
        $startStr = $periodStart->toDateString();
        $endNextStr = $periodEndNext->toDateString();

        $receiptRows = DB::table('fee_receipt_allocations')
            ->join('fee_receipts', 'fee_receipts.id', '=', 'fee_receipt_allocations.fee_receipt_id')
            ->join('fee_charges', 'fee_charges.id', '=', 'fee_receipt_allocations.fee_charge_id')
            ->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
            ->join('enrollments', 'enrollments.id', '=', 'fee_receipts.enrollment_id')
            ->where('fee_receipt_allocations.school_id', $school->id)
            ->where('fee_receipts.school_id', $school->id)
            ->where('enrollments.student_id', $student->id)
            ->where('fee_heads.category', FeeHeadCategory::Tuition->value)
            ->whereNull('fee_receipts.cancelled_at')
            ->where('fee_receipts.paid_on', '>=', $startStr)
            ->where('fee_receipts.paid_on', '<', $endNextStr)
            ->groupBy('fee_receipts.id', 'fee_receipts.receipt_number_formatted', 'fee_receipts.paid_on', 'fee_receipts.enrollment_id')
            ->orderBy('fee_receipts.paid_on')
            ->orderBy('fee_receipts.id')
            ->selectRaw('fee_receipts.receipt_number_formatted, fee_receipts.paid_on, fee_receipts.enrollment_id, SUM(fee_receipt_allocations.amount_paise) as tuition_paise')
            ->get();

        $refundRows = DB::table('fee_refund_lines')
            ->join('fee_refunds', 'fee_refunds.id', '=', 'fee_refund_lines.fee_refund_id')
            ->join('fee_charges', 'fee_charges.id', '=', 'fee_refund_lines.fee_charge_id')
            ->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
            ->join('enrollments', 'enrollments.id', '=', 'fee_refunds.enrollment_id')
            ->where('fee_refund_lines.school_id', $school->id)
            ->where('fee_refunds.school_id', $school->id)
            ->where('enrollments.student_id', $student->id)
            ->where('fee_heads.category', FeeHeadCategory::Tuition->value)
            ->whereNull('fee_refunds.cancelled_at')
            ->where('fee_refunds.refunded_on', '>=', $startStr)
            ->where('fee_refunds.refunded_on', '<', $endNextStr)
            ->groupBy('fee_refunds.id', 'fee_refunds.refund_number_formatted', 'fee_refunds.refunded_on')
            ->orderBy('fee_refunds.refunded_on')
            ->orderBy('fee_refunds.id')
            ->selectRaw('fee_refunds.refund_number_formatted, fee_refunds.refunded_on, SUM(fee_refund_lines.amount_paise) as tuition_paise')
            ->get();

        $receipts = [];
        $totalPaid = 0;
        $enrollmentIds = [];

        foreach ($receiptRows as $row) {
            $tuitionPaise = (int) $row->tuition_paise;
            $totalPaid += $tuitionPaise;
            $enrollmentIds[(string) $row->enrollment_id] = true;
            $receipts[] = [
                'receipt_number_formatted' => (string) $row->receipt_number_formatted,
                'paid_on' => substr((string) $row->paid_on, 0, 10),
                'tuition_paise' => $tuitionPaise,
            ];
        }

        $refunds = [];
        $totalRefunded = 0;

        foreach ($refundRows as $row) {
            $tuitionPaise = (int) $row->tuition_paise;
            $totalRefunded += $tuitionPaise;
            $refunds[] = [
                'refund_number_formatted' => (string) $row->refund_number_formatted,
                'refunded_on' => substr((string) $row->refunded_on, 0, 10),
                'tuition_paise' => $tuitionPaise,
            ];
        }

        $guardian = DB::table('student_guardian')
            ->join('guardians', 'guardians.id', '=', 'student_guardian.guardian_id')
            ->where('student_guardian.school_id', $school->id)
            ->where('student_guardian.student_id', $student->id)
            ->where('student_guardian.is_primary', true)
            ->first(['guardians.name', 'student_guardian.relationship']);

        return [
            'financial_year_label' => self::financialYearLabel($financialYearStart),
            'period_start' => $startStr,
            'period_end' => $periodEndNext->subDay()->toDateString(),
            'student_name' => $student->name,
            'admission_no' => $student->admission_no,
            'guardian_name' => $guardian !== null ? (string) $guardian->name : null,
            'guardian_relationship' => $guardian !== null ? GuardianRelationship::tryFrom((string) $guardian->relationship)?->label() : null,
            'classes' => $this->classLabels($school, array_keys($enrollmentIds)),
            'receipts' => $receipts,
            'refunds' => $refunds,
            'total_paid_paise' => $totalPaid,
            'total_refunded_paise' => $totalRefunded,
            'net_paise' => $totalPaid - $totalRefunded,
        ];
    }

    /**
     * List the financial years, newest first, in which the student paid any tuition on a non-cancelled receipt.
     *
     * @return list<int>
     */
    public static function financialYearsWithTuition(string $schoolId, string $studentId): array
    {
        $paidOnDates = DB::table('fee_receipt_allocations')
            ->join('fee_receipts', 'fee_receipts.id', '=', 'fee_receipt_allocations.fee_receipt_id')
            ->join('fee_charges', 'fee_charges.id', '=', 'fee_receipt_allocations.fee_charge_id')
            ->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
            ->join('enrollments', 'enrollments.id', '=', 'fee_receipts.enrollment_id')
            ->where('fee_receipts.school_id', $schoolId)
            ->where('enrollments.student_id', $studentId)
            ->where('fee_heads.category', FeeHeadCategory::Tuition->value)
            ->whereNull('fee_receipts.cancelled_at')
            ->distinct()
            ->pluck('fee_receipts.paid_on');

        $years = [];

        foreach ($paidOnDates as $paidOn) {
            $date = CarbonImmutable::parse(substr((string) $paidOn, 0, 10));
            $years[self::financialYearStartOn($date)] = true;
        }

        $startYears = array_keys($years);
        rsort($startYears);

        return $startYears;
    }

    /**
     * The calendar year in which the financial year containing the date began.
     */
    public static function financialYearStartOn(CarbonImmutable $date): int
    {
        return $date->month >= 4 ? $date->year : $date->year - 1;
    }

    /**
     * Label a financial year the way Indian forms write it, such as 2026-27.
     */
    public static function financialYearLabel(int $financialYearStart): string
    {
        return sprintf('%d-%02d', $financialYearStart, ($financialYearStart + 1) % 100);
    }

    /**
     * Describe the classes the paid tuition was for, such as "Class 5 - A (2026-27)", oldest year first.
     *
     * @param  list<string>  $enrollmentIds
     * @return list<string>
     */
    private function classLabels(School $school, array $enrollmentIds): array
    {
        if ($enrollmentIds === []) {
            return [];
        }

        return array_values(DB::table('enrollments')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->join('academic_years', 'academic_years.id', '=', 'enrollments.academic_year_id')
            ->where('enrollments.school_id', $school->id)
            ->whereIn('enrollments.id', $enrollmentIds)
            ->orderBy('academic_years.starts_on')
            ->get(['classes.name as class_name', 'sections.name as section_name', 'academic_years.name as year_name'])
            ->map(static fn (object $row): string => sprintf('%s - %s (%s)', (string) $row->class_name, (string) $row->section_name, (string) $row->year_name))
            ->all());
    }
}
