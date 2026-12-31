<?php

namespace App\Actions\AcademicYears;

use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * List what the office should look at before closing an academic year, such as exams still open for marks.
 *
 * Nothing here blocks closing: each item explains what closing will mean for it, so the school decides.
 */
class GetAcademicYearCloseChecklist
{
    /**
     * Build the checklist items that apply to the year, warnings first.
     *
     * @return list<array{key: string, variant: string, heading: string, text: string}>
     */
    public function handle(AcademicYear $academicYear): array
    {
        $schoolId = $academicYear->school_id;
        $items = [];

        $hasLaterYear = DB::table('academic_years')
            ->where('school_id', $schoolId)
            ->where('starts_on', '>', $academicYear->starts_on->toDateString())
            ->exists();

        if (! $hasLaterYear) {
            $items[] = [
                'key' => 'no_next_year',
                'variant' => 'warning',
                'heading' => __('The next academic year has not been added yet'),
                'text' => __('Add it and set up its classes, sections and fees first, so the school is not left without a year to work in.'),
            ];
        }

        $unlockedExams = DB::table('exams')
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYear->id)
            ->whereNull('locked_at')
            ->count();

        if ($unlockedExams > 0) {
            $items[] = [
                'key' => 'unlocked_exams',
                'variant' => 'warning',
                'heading' => trans_choice(':count exam is not locked yet|:count exams are not locked yet', $unlockedExams, ['count' => $unlockedExams]),
                'text' => __('Check and lock the results first. After closing, marks of this year cannot be entered or changed.'),
            ];
        }

        $dues = DB::table('fee_charges')
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYear->id)
            ->whereNull('cancelled_at')
            ->whereRaw('(amount_paise - concession_paise - paid_paise) > 0')
            ->selectRaw('COUNT(DISTINCT enrollment_id) as students_count, COALESCE(SUM(amount_paise - concession_paise - paid_paise), 0) as owed_paise')
            ->first();
        $studentsOwing = $dues !== null ? (int) $dues->students_count : 0;

        if ($studentsOwing > 0) {
            $items[] = [
                'key' => 'fee_dues',
                'variant' => 'info',
                'heading' => trans_choice(':count student still owes :amount for this year|:count students still owe :amount for this year', $studentsOwing, [
                    'count' => $studentsOwing,
                    'amount' => Money::format((int) $dues->owed_paise),
                ]),
                'text' => __('The dues stay on their records. Students enrolled next year show them as previous years\' dues, and they can still be collected.'),
            ];
        }

        $heldDeposits = DB::table('fee_charges')
            ->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
            ->join('enrollments', 'enrollments.id', '=', 'fee_charges.enrollment_id')
            ->where('fee_charges.school_id', $schoolId)
            ->where('fee_charges.academic_year_id', $academicYear->id)
            ->where('fee_heads.is_refundable', true)
            ->where('enrollments.status', EnrollmentStatus::Left->value)
            ->whereNull('fee_charges.cancelled_at')
            ->whereColumn('fee_charges.paid_paise', '>', 'fee_charges.refunded_paise')
            ->selectRaw('COUNT(DISTINCT fee_charges.enrollment_id) as students_count, COALESCE(SUM(fee_charges.paid_paise - fee_charges.refunded_paise), 0) as held_paise')
            ->first();
        $studentsWithDeposits = $heldDeposits !== null ? (int) $heldDeposits->students_count : 0;

        if ($studentsWithDeposits > 0) {
            $items[] = [
                'key' => 'held_deposits',
                'variant' => 'warning',
                'heading' => trans_choice(':count student who left still has :amount of refundable deposits held|:count students who left still have :amount of refundable deposits held', $studentsWithDeposits, [
                    'count' => $studentsWithDeposits,
                    'amount' => Money::format((int) $heldDeposits->held_paise),
                ]),
                'text' => __('Refunds are recorded in the year of the refund date, so they can still be paid after closing. Check the list so none is forgotten.'),
            ];
        }

        return $items;
    }
}
