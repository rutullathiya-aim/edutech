<?php

namespace App\Actions\Fees\Reports;

use App\Enums\PaymentMode;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class GetDayBookReport
{
    /**
     * Build the day-book collection report for a date range in a single constant query.
     *
     * Cancelled receipts are separated and excluded from all collection totals, mode breakdowns, and collector totals.
     *
     * @return array{
     *     start_date: string,
     *     end_date: string,
     *     active_count: int,
     *     total_collected_paise: int,
     *     cancelled_count: int,
     *     cancelled_total_paise: int,
     *     by_mode: list<array{mode: string, label: string, count: int, total_paise: int}>,
     *     by_collector: list<array{collector_id: string, collector_name: string, count: int, total_paise: int}>,
     *     active_receipts: list<array{
     *         id: string,
     *         receipt_number: int,
     *         receipt_number_formatted: string,
     *         paid_on: string,
     *         amount_paise: int,
     *         payment_mode: string,
     *         payment_mode_label: string,
     *         reference: string|null,
     *         student_name: string,
     *         admission_no: string,
     *         grade_name: string,
     *         section_name: string,
     *         academic_year_name: string,
     *         collector_name: string,
     *     }>,
     *     cancelled_receipts: list<array{
     *         id: string,
     *         receipt_number: int,
     *         receipt_number_formatted: string,
     *         paid_on: string,
     *         amount_paise: int,
     *         payment_mode: string,
     *         payment_mode_label: string,
     *         student_name: string,
     *         admission_no: string,
     *         grade_name: string,
     *         section_name: string,
     *         academic_year_name: string,
     *         collector_name: string,
     *         canceller_name: string|null,
     *         cancel_reason: string|null,
     *     }>,
     * }
     */
    public function handle(
        User $actor,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): array {
        $school = CurrentSchool::getOrFail();

        Gate::forUser($actor)->authorize('viewAny', FeeReceipt::class);

        [$startStr, $endStr] = $this->parseDateRange($school, $startDate, $endDate);

        $rows = DB::table('fee_receipts')
            ->join('enrollments', 'enrollments.id', '=', 'fee_receipts.enrollment_id')
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('grades', 'grades.id', '=', 'sections.grade_id')
            ->join('academic_years', 'academic_years.id', '=', 'fee_receipts.academic_year_id')
            ->join('users as collector', 'collector.id', '=', 'fee_receipts.collected_by')
            ->leftJoin('users as canceller', 'canceller.id', '=', 'fee_receipts.cancelled_by')
            ->where('fee_receipts.school_id', $school->id)
            ->where('fee_receipts.paid_on', '>=', $startStr)
            ->where('fee_receipts.paid_on', '<=', $endStr)
            ->orderBy('fee_receipts.paid_on')
            ->orderBy('fee_receipts.receipt_number')
            ->select([
                'fee_receipts.id',
                'fee_receipts.receipt_number',
                'fee_receipts.receipt_number_formatted',
                'fee_receipts.paid_on',
                'fee_receipts.amount_paise',
                'fee_receipts.payment_mode',
                'fee_receipts.reference',
                'fee_receipts.collected_by',
                'fee_receipts.cancelled_at',
                'fee_receipts.cancel_reason',
                'students.name as student_name',
                'students.admission_no',
                'grades.name as grade_name',
                'sections.name as section_name',
                'academic_years.name as academic_year_name',
                'collector.name as collector_name',
                'canceller.name as canceller_name',
            ])
            ->get();

        $activeReceipts = [];
        $cancelledReceipts = [];
        $totalCollectedPaise = 0;
        $cancelledTotalPaise = 0;

        /** @var array<string, array{mode: string, label: string, count: int, total_paise: int}> $modeTotals */
        $modeTotals = [];

        /** @var array<string, array{collector_id: string, collector_name: string, count: int, total_paise: int}> $collectorTotals */
        $collectorTotals = [];

        foreach ($rows as $row) {
            $modeEnum = PaymentMode::from((string) $row->payment_mode);
            $amountPaise = (int) $row->amount_paise;
            $paidOn = substr((string) $row->paid_on, 0, 10);

            if ($row->cancelled_at !== null) {
                $cancelledTotalPaise += $amountPaise;
                $cancelledReceipts[] = [
                    'id' => (string) $row->id,
                    'receipt_number' => (int) $row->receipt_number,
                    'receipt_number_formatted' => (string) $row->receipt_number_formatted,
                    'paid_on' => $paidOn,
                    'amount_paise' => $amountPaise,
                    'payment_mode' => $modeEnum->value,
                    'payment_mode_label' => $modeEnum->label(),
                    'student_name' => (string) $row->student_name,
                    'admission_no' => (string) $row->admission_no,
                    'grade_name' => (string) $row->grade_name,
                    'section_name' => (string) $row->section_name,
                    'academic_year_name' => (string) $row->academic_year_name,
                    'collector_name' => (string) $row->collector_name,
                    'canceller_name' => $row->canceller_name !== null ? (string) $row->canceller_name : null,
                    'cancel_reason' => $row->cancel_reason !== null ? (string) $row->cancel_reason : null,
                ];

                continue;
            }

            $totalCollectedPaise += $amountPaise;

            if (! isset($modeTotals[$modeEnum->value])) {
                $modeTotals[$modeEnum->value] = [
                    'mode' => $modeEnum->value,
                    'label' => $modeEnum->label(),
                    'count' => 0,
                    'total_paise' => 0,
                ];
            }

            $modeTotals[$modeEnum->value]['count']++;
            $modeTotals[$modeEnum->value]['total_paise'] += $amountPaise;

            $collectorId = (string) $row->collected_by;

            if (! isset($collectorTotals[$collectorId])) {
                $collectorTotals[$collectorId] = [
                    'collector_id' => $collectorId,
                    'collector_name' => (string) $row->collector_name,
                    'count' => 0,
                    'total_paise' => 0,
                ];
            }

            $collectorTotals[$collectorId]['count']++;
            $collectorTotals[$collectorId]['total_paise'] += $amountPaise;

            $activeReceipts[] = [
                'id' => (string) $row->id,
                'receipt_number' => (int) $row->receipt_number,
                'receipt_number_formatted' => (string) $row->receipt_number_formatted,
                'paid_on' => $paidOn,
                'amount_paise' => $amountPaise,
                'payment_mode' => $modeEnum->value,
                'payment_mode_label' => $modeEnum->label(),
                'reference' => $row->reference !== null ? (string) $row->reference : null,
                'student_name' => (string) $row->student_name,
                'admission_no' => (string) $row->admission_no,
                'grade_name' => (string) $row->grade_name,
                'section_name' => (string) $row->section_name,
                'academic_year_name' => (string) $row->academic_year_name,
                'collector_name' => (string) $row->collector_name,
            ];
        }

        $nonZeroModes = [];

        foreach (PaymentMode::cases() as $modeCase) {
            if (isset($modeTotals[$modeCase->value])) {
                $nonZeroModes[] = $modeTotals[$modeCase->value];
            }
        }

        $collectors = array_values($collectorTotals);
        usort($collectors, static function (array $a, array $b): int {
            $byTotal = $b['total_paise'] <=> $a['total_paise'];

            return $byTotal !== 0 ? $byTotal : strcmp($a['collector_name'], $b['collector_name']);
        });

        return [
            'start_date' => $startStr,
            'end_date' => $endStr,
            'active_count' => count($activeReceipts),
            'total_collected_paise' => $totalCollectedPaise,
            'cancelled_count' => count($cancelledReceipts),
            'cancelled_total_paise' => $cancelledTotalPaise,
            'by_mode' => $nonZeroModes,
            'by_collector' => $collectors,
            'active_receipts' => $activeReceipts,
            'cancelled_receipts' => $cancelledReceipts,
        ];
    }

    /**
     * Validate and normalize strict YYYY-MM-DD start/end bounds in the school's timezone.
     *
     * @return array{0: string, 1: string}
     */
    private function parseDateRange(
        School $school,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): array {
        $rawStart = $startDate instanceof CarbonInterface ? $startDate->toDateString() : trim($startDate);
        $rawEnd = $endDate instanceof CarbonInterface ? $endDate->toDateString() : trim($endDate);

        Validator::make(
            ['start_date' => $rawStart, 'end_date' => $rawEnd],
            ['start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['required', 'date_format:Y-m-d']],
            [
                'start_date.date_format' => __('From date must be in YYYY-MM-DD format.'),
                'end_date.date_format' => __('To date must be in YYYY-MM-DD format.'),
            ],
        )->validate();

        $timezone = $school->timezone !== '' ? $school->timezone : 'Asia/Kolkata';
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $rawStart, $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $rawEnd, $timezone);

        if (! $start instanceof CarbonImmutable || $start->toDateString() !== $rawStart) {
            throw ValidationException::withMessages([
                'start_date' => __('Please choose a valid from date.'),
            ]);
        }

        if (! $end instanceof CarbonImmutable || $end->toDateString() !== $rawEnd) {
            throw ValidationException::withMessages([
                'end_date' => __('Please choose a valid to date.'),
            ]);
        }

        if ($start->greaterThan($end)) {
            throw ValidationException::withMessages([
                'end_date' => __('End date must be on or after the start date.'),
            ]);
        }

        return [$rawStart, $rawEnd];
    }
}
