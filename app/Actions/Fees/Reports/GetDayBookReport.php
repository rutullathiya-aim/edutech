<?php

namespace App\Actions\Fees\Reports;

use App\Enums\PaymentMode;
use App\Models\FeeReceipt;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use stdClass;

class GetDayBookReport
{
    /**
     * Maximum inclusive calendar days permitted for the interactive on-screen Day Book.
     */
    public const int SCREEN_MAX_DAYS = 31;

    /**
     * Maximum inclusive calendar days permitted for XLSX Day Book exports.
     */
    public const int EXPORT_MAX_DAYS = 366;

    /**
     * Number of receipt rows shown per page on screen.
     */
    public const int DEFAULT_PER_PAGE = 50;

    /**
     * Build the paginated on-screen Day Book report with full-range SQL GROUP BY totals.
     *
     * Cancelled receipts are aggregated separately and excluded from all collection totals. Refunds paid in the range are
     * listed and netted off the collection.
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
     *     refund_count: int,
     *     total_refunded_paise: int,
     *     net_collected_paise: int,
     *     refunds: list<array{
     *         id: string,
     *         refund_number_formatted: string,
     *         refunded_on: string,
     *         amount_paise: int,
     *         payment_mode_label: string,
     *         reason: string,
     *         student_name: string,
     *         admission_no: string,
     *         photo_path: string|null,
     *         class_name: string,
     *         section_name: string,
     *         refunded_by_name: string,
     *     }>,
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
     *         photo_path: string|null,
     *         class_name: string,
     *         section_name: string,
     *         academic_year_name: string,
     *         collector_name: string,
     *     }>,
     *     active_paginator: LengthAwarePaginator<int, array<string, mixed>>,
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
     *         photo_path: string|null,
     *         class_name: string,
     *         section_name: string,
     *         academic_year_name: string,
     *         collector_name: string,
     *         canceller_name: string|null,
     *         cancel_reason: string|null,
     *     }>,
     *     cancelled_paginator: LengthAwarePaginator<int, array<string, mixed>>,
     * }
     */
    public function handle(
        User $actor,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
        int $maxRangeDays = self::SCREEN_MAX_DAYS,
        int $perPage = self::DEFAULT_PER_PAGE,
        int $activePage = 1,
        int $cancelledPage = 1,
    ): array {
        $school = CurrentSchool::getOrFail();

        Gate::forUser($actor)->authorize('viewAny', FeeReceipt::class);

        [$startStr, $endStr] = $this->parseDateRange($startDate, $endDate, $maxRangeDays);

        $summary = $this->summarizeRange($school->id, $startStr, $endStr);
        $safePerPage = max(1, $perPage);

        $activeTotalPages = max(1, (int) ceil($summary['active_count'] / $safePerPage));
        $safeActivePage = min(max(1, $activePage), $activeTotalPages);

        $activeRows = [];

        if ($summary['active_count'] > 0) {
            $fetchedActive = $this->receiptsQuery($school->id, $startStr, $endStr, cancelledOnly: false)
                ->limit($safePerPage)
                ->offset(($safeActivePage - 1) * $safePerPage)
                ->get();

            foreach ($fetchedActive as $row) {
                $activeRows[] = $this->mapActiveReceiptRow($row);
            }
        }

        /** @var LengthAwarePaginator<int, array<string, mixed>> $activePaginator */
        $activePaginator = new LengthAwarePaginator(
            items: $activeRows,
            total: $summary['active_count'],
            perPage: $safePerPage,
            currentPage: $safeActivePage,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'activePage',
            ],
        );

        $cancelledTotalPages = max(1, (int) ceil($summary['cancelled_count'] / $safePerPage));
        $safeCancelledPage = min(max(1, $cancelledPage), $cancelledTotalPages);

        $cancelledRows = [];

        if ($summary['cancelled_count'] > 0) {
            $fetchedCancelled = $this->receiptsQuery($school->id, $startStr, $endStr, cancelledOnly: true)
                ->limit($safePerPage)
                ->offset(($safeCancelledPage - 1) * $safePerPage)
                ->get();

            foreach ($fetchedCancelled as $row) {
                $cancelledRows[] = $this->mapCancelledReceiptRow($row);
            }
        }

        /** @var LengthAwarePaginator<int, array<string, mixed>> $cancelledPaginator */
        $cancelledPaginator = new LengthAwarePaginator(
            items: $cancelledRows,
            total: $summary['cancelled_count'],
            perPage: $safePerPage,
            currentPage: $safeCancelledPage,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'cancelledPage',
            ],
        );

        return [
            'start_date' => $startStr,
            'end_date' => $endStr,
            'active_count' => $summary['active_count'],
            'total_collected_paise' => $summary['total_collected_paise'],
            'cancelled_count' => $summary['cancelled_count'],
            'cancelled_total_paise' => $summary['cancelled_total_paise'],
            'by_mode' => $summary['by_mode'],
            'by_collector' => $summary['by_collector'],
            ...$this->summarizeRefunds($school->id, $startStr, $endStr, $summary['total_collected_paise']),
            'active_receipts' => $activeRows,
            'active_paginator' => $activePaginator,
            'cancelled_receipts' => $cancelledRows,
            'cancelled_paginator' => $cancelledPaginator,
        ];
    }

    /**
     * Prepare SQL-aggregated totals and lazy receipt streams for up to one full academic year XLSX export.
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
     *     refund_count: int,
     *     total_refunded_paise: int,
     *     net_collected_paise: int,
     *     refunds: list<array{
     *         id: string,
     *         refund_number_formatted: string,
     *         refunded_on: string,
     *         amount_paise: int,
     *         payment_mode_label: string,
     *         reason: string,
     *         student_name: string,
     *         admission_no: string,
     *         photo_path: string|null,
     *         class_name: string,
     *         section_name: string,
     *         refunded_by_name: string,
     *     }>,
     *     active_cursor: LazyCollection<int, array{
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
     *         photo_path: string|null,
     *         class_name: string,
     *         section_name: string,
     *         academic_year_name: string,
     *         collector_name: string,
     *     }>,
     *     cancelled_cursor: LazyCollection<int, array{
     *         id: string,
     *         receipt_number: int,
     *         receipt_number_formatted: string,
     *         paid_on: string,
     *         amount_paise: int,
     *         payment_mode: string,
     *         payment_mode_label: string,
     *         student_name: string,
     *         admission_no: string,
     *         photo_path: string|null,
     *         class_name: string,
     *         section_name: string,
     *         academic_year_name: string,
     *         collector_name: string,
     *         canceller_name: string|null,
     *         cancel_reason: string|null,
     *     }>,
     * }
     */
    public function forExport(
        User $actor,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): array {
        $school = CurrentSchool::getOrFail();

        Gate::forUser($actor)->authorize('viewAny', FeeReceipt::class);

        [$startStr, $endStr] = $this->parseDateRange($startDate, $endDate, self::EXPORT_MAX_DAYS);

        $summary = $this->summarizeRange($school->id, $startStr, $endStr);

        $activeCursor = $summary['active_count'] > 0
            ? $this->receiptsQuery($school->id, $startStr, $endStr, cancelledOnly: false)
                ->lazy(500)
                ->map(fn (stdClass $row): array => $this->mapActiveReceiptRow($row))
            : LazyCollection::empty();

        $cancelledCursor = $summary['cancelled_count'] > 0
            ? $this->receiptsQuery($school->id, $startStr, $endStr, cancelledOnly: true)
                ->lazy(500)
                ->map(fn (stdClass $row): array => $this->mapCancelledReceiptRow($row))
            : LazyCollection::empty();

        return [
            'start_date' => $startStr,
            'end_date' => $endStr,
            'active_count' => $summary['active_count'],
            'total_collected_paise' => $summary['total_collected_paise'],
            'cancelled_count' => $summary['cancelled_count'],
            'cancelled_total_paise' => $summary['cancelled_total_paise'],
            'by_mode' => $summary['by_mode'],
            'by_collector' => $summary['by_collector'],
            ...$this->summarizeRefunds($school->id, $startStr, $endStr, $summary['total_collected_paise']),
            'active_cursor' => $activeCursor,
            'cancelled_cursor' => $cancelledCursor,
        ];
    }

    /**
     * Compute full-range active totals by mode, active totals by collector, and cancelled totals in 3 SQL queries.
     *
     * @return array{
     *     active_count: int,
     *     total_collected_paise: int,
     *     cancelled_count: int,
     *     cancelled_total_paise: int,
     *     by_mode: list<array{mode: string, label: string, count: int, total_paise: int}>,
     *     by_collector: list<array{collector_id: string, collector_name: string, count: int, total_paise: int}>,
     * }
     */
    private function summarizeRange(string $schoolId, string $startStr, string $endStr): array
    {
        $endNextStr = CarbonImmutable::parse($endStr)->addDay()->toDateString();

        $modeRows = DB::table('fee_receipts')
            ->where('school_id', $schoolId)
            ->whereNull('cancelled_at')
            ->where('paid_on', '>=', $startStr)
            ->where('paid_on', '<', $endNextStr)
            ->groupBy('payment_mode')
            ->selectRaw('payment_mode, COUNT(*) as receipt_count, COALESCE(SUM(amount_paise), 0) as total_paise')
            ->get()
            ->keyBy('payment_mode');

        $activeCount = 0;
        $totalCollectedPaise = 0;
        $byMode = [];

        foreach (PaymentMode::cases() as $modeCase) {
            $row = $modeRows->get($modeCase->value);

            if ($row === null) {
                continue;
            }

            $count = (int) $row->receipt_count;
            $amount = (int) $row->total_paise;
            $activeCount += $count;
            $totalCollectedPaise += $amount;

            $byMode[] = [
                'mode' => $modeCase->value,
                'label' => $modeCase->label(),
                'count' => $count,
                'total_paise' => $amount,
            ];
        }

        $collectorRows = DB::table('fee_receipts')
            ->join('users as collector', 'collector.id', '=', 'fee_receipts.collected_by')
            ->where('fee_receipts.school_id', $schoolId)
            ->whereNull('fee_receipts.cancelled_at')
            ->where('fee_receipts.paid_on', '>=', $startStr)
            ->where('fee_receipts.paid_on', '<', $endNextStr)
            ->groupBy('fee_receipts.collected_by', 'collector.name')
            ->selectRaw('fee_receipts.collected_by as collector_id, collector.name as collector_name, COUNT(*) as receipt_count, COALESCE(SUM(fee_receipts.amount_paise), 0) as total_paise')
            ->orderByDesc('total_paise')
            ->orderBy('collector.name')
            ->get();

        $byCollector = [];

        foreach ($collectorRows as $collectorRow) {
            $byCollector[] = [
                'collector_id' => (string) $collectorRow->collector_id,
                'collector_name' => (string) $collectorRow->collector_name,
                'count' => (int) $collectorRow->receipt_count,
                'total_paise' => (int) $collectorRow->total_paise,
            ];
        }

        $cancelledAgg = DB::table('fee_receipts')
            ->where('school_id', $schoolId)
            ->whereNotNull('cancelled_at')
            ->where('paid_on', '>=', $startStr)
            ->where('paid_on', '<', $endNextStr)
            ->selectRaw('COUNT(*) as receipt_count, COALESCE(SUM(amount_paise), 0) as total_paise')
            ->first();

        return [
            'active_count' => $activeCount,
            'total_collected_paise' => $totalCollectedPaise,
            'cancelled_count' => $cancelledAgg !== null && is_numeric($cancelledAgg->receipt_count) ? (int) $cancelledAgg->receipt_count : 0,
            'cancelled_total_paise' => $cancelledAgg !== null && is_numeric($cancelledAgg->total_paise) ? (int) $cancelledAgg->total_paise : 0,
            'by_mode' => $byMode,
            'by_collector' => $byCollector,
        ];
    }

    /**
     * List the refunds paid in [startStr, endStr], cancelled ones excluded, and net them off the collection.
     *
     * @return array{
     *     refund_count: int,
     *     total_refunded_paise: int,
     *     net_collected_paise: int,
     *     refunds: list<array{
     *         id: string,
     *         refund_number_formatted: string,
     *         refunded_on: string,
     *         amount_paise: int,
     *         payment_mode_label: string,
     *         reason: string,
     *         student_name: string,
     *         admission_no: string,
     *         photo_path: string|null,
     *         class_name: string,
     *         section_name: string,
     *         refunded_by_name: string,
     *     }>,
     * }
     */
    private function summarizeRefunds(string $schoolId, string $startStr, string $endStr, int $totalCollectedPaise): array
    {
        $endNextStr = CarbonImmutable::parse($endStr)->addDay()->toDateString();

        $refundRows = DB::table('fee_refunds')
            ->join('enrollments', 'enrollments.id', '=', 'fee_refunds.enrollment_id')
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->join('users as refunder', 'refunder.id', '=', 'fee_refunds.refunded_by')
            ->where('fee_refunds.school_id', $schoolId)
            ->whereNull('fee_refunds.cancelled_at')
            ->where('fee_refunds.refunded_on', '>=', $startStr)
            ->where('fee_refunds.refunded_on', '<', $endNextStr)
            ->orderBy('fee_refunds.refunded_on')
            ->orderBy('fee_refunds.refund_number')
            ->orderBy('fee_refunds.id')
            ->get([
                'fee_refunds.id',
                'fee_refunds.refund_number_formatted',
                'fee_refunds.refunded_on',
                'fee_refunds.amount_paise',
                'fee_refunds.payment_mode',
                'fee_refunds.reason',
                'students.name as student_name',
                'students.admission_no',
                'students.photo_path',
                'classes.name as class_name',
                'sections.name as section_name',
                'refunder.name as refunded_by_name',
            ]);

        $refunds = [];
        $totalRefundedPaise = 0;

        foreach ($refundRows as $row) {
            $amountPaise = (int) $row->amount_paise;
            $totalRefundedPaise += $amountPaise;

            $refunds[] = [
                'id' => (string) $row->id,
                'refund_number_formatted' => (string) $row->refund_number_formatted,
                'refunded_on' => substr((string) $row->refunded_on, 0, 10),
                'amount_paise' => $amountPaise,
                'payment_mode_label' => PaymentMode::from((string) $row->payment_mode)->label(),
                'reason' => (string) $row->reason,
                'student_name' => (string) $row->student_name,
                'admission_no' => (string) $row->admission_no,
                'photo_path' => is_string($row->photo_path) ? $row->photo_path : null,
                'class_name' => (string) $row->class_name,
                'section_name' => (string) $row->section_name,
                'refunded_by_name' => (string) $row->refunded_by_name,
            ];
        }

        return [
            'refund_count' => count($refunds),
            'total_refunded_paise' => $totalRefundedPaise,
            'net_collected_paise' => $totalCollectedPaise - $totalRefundedPaise,
            'refunds' => $refunds,
        ];
    }

    /**
     * Build the base query for ordered active or cancelled receipts in [startStr, endStr].
     */
    private function receiptsQuery(string $schoolId, string $startStr, string $endStr, bool $cancelledOnly): Builder
    {
        $endNextStr = CarbonImmutable::parse($endStr)->addDay()->toDateString();

        return DB::table('fee_receipts')
            ->join('enrollments', 'enrollments.id', '=', 'fee_receipts.enrollment_id')
            ->join('students', 'students.id', '=', 'enrollments.student_id')
            ->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->join('academic_years', 'academic_years.id', '=', 'fee_receipts.academic_year_id')
            ->join('users as collector', 'collector.id', '=', 'fee_receipts.collected_by')
            ->leftJoin('users as canceller', 'canceller.id', '=', 'fee_receipts.cancelled_by')
            ->where('fee_receipts.school_id', $schoolId)
            ->where('fee_receipts.paid_on', '>=', $startStr)
            ->where('fee_receipts.paid_on', '<', $endNextStr)
            ->when(
                $cancelledOnly,
                static fn (Builder $query): Builder => $query->whereNotNull('fee_receipts.cancelled_at'),
                static fn (Builder $query): Builder => $query->whereNull('fee_receipts.cancelled_at'),
            )
            ->orderBy('fee_receipts.paid_on')
            ->orderBy('fee_receipts.receipt_number')
            ->orderBy('fee_receipts.id')
            ->select([
                'fee_receipts.id',
                'fee_receipts.receipt_number',
                'fee_receipts.receipt_number_formatted',
                'fee_receipts.paid_on',
                'fee_receipts.amount_paise',
                'fee_receipts.payment_mode',
                'fee_receipts.reference',
                'fee_receipts.cancel_reason',
                'students.name as student_name',
                'students.admission_no',
                'students.photo_path',
                'classes.name as class_name',
                'sections.name as section_name',
                'academic_years.name as academic_year_name',
                'collector.name as collector_name',
                'canceller.name as canceller_name',
            ]);
    }

    /**
     * Map a raw active receipt row into typed array shape.
     *
     * @return array{
     *     id: string,
     *     receipt_number: int,
     *     receipt_number_formatted: string,
     *     paid_on: string,
     *     amount_paise: int,
     *     payment_mode: string,
     *     payment_mode_label: string,
     *     reference: string|null,
     *     student_name: string,
     *     admission_no: string,
     *     photo_path: string|null,
     *     class_name: string,
     *     section_name: string,
     *     academic_year_name: string,
     *     collector_name: string,
     * }
     */
    private function mapActiveReceiptRow(stdClass $row): array
    {
        $modeEnum = PaymentMode::from((string) $row->payment_mode);

        return [
            'id' => (string) $row->id,
            'receipt_number' => (int) $row->receipt_number,
            'receipt_number_formatted' => (string) $row->receipt_number_formatted,
            'paid_on' => substr((string) $row->paid_on, 0, 10),
            'amount_paise' => (int) $row->amount_paise,
            'payment_mode' => $modeEnum->value,
            'payment_mode_label' => $modeEnum->label(),
            'reference' => $row->reference !== null ? (string) $row->reference : null,
            'student_name' => (string) $row->student_name,
            'admission_no' => (string) $row->admission_no,
            'photo_path' => is_string($row->photo_path) ? $row->photo_path : null,
            'class_name' => (string) $row->class_name,
            'section_name' => (string) $row->section_name,
            'academic_year_name' => (string) $row->academic_year_name,
            'collector_name' => (string) $row->collector_name,
        ];
    }

    /**
     * Map a raw cancelled receipt row into typed array shape.
     *
     * @return array{
     *     id: string,
     *     receipt_number: int,
     *     receipt_number_formatted: string,
     *     paid_on: string,
     *     amount_paise: int,
     *     payment_mode: string,
     *     payment_mode_label: string,
     *     student_name: string,
     *     admission_no: string,
     *     photo_path: string|null,
     *     class_name: string,
     *     section_name: string,
     *     academic_year_name: string,
     *     collector_name: string,
     *     canceller_name: string|null,
     *     cancel_reason: string|null,
     * }
     */
    private function mapCancelledReceiptRow(stdClass $row): array
    {
        $modeEnum = PaymentMode::from((string) $row->payment_mode);

        return [
            'id' => (string) $row->id,
            'receipt_number' => (int) $row->receipt_number,
            'receipt_number_formatted' => (string) $row->receipt_number_formatted,
            'paid_on' => substr((string) $row->paid_on, 0, 10),
            'amount_paise' => (int) $row->amount_paise,
            'payment_mode' => $modeEnum->value,
            'payment_mode_label' => $modeEnum->label(),
            'student_name' => (string) $row->student_name,
            'admission_no' => (string) $row->admission_no,
            'photo_path' => is_string($row->photo_path) ? $row->photo_path : null,
            'class_name' => (string) $row->class_name,
            'section_name' => (string) $row->section_name,
            'academic_year_name' => (string) $row->academic_year_name,
            'collector_name' => (string) $row->collector_name,
            'canceller_name' => $row->canceller_name !== null ? (string) $row->canceller_name : null,
            'cancel_reason' => $row->cancel_reason !== null ? (string) $row->cancel_reason : null,
        ];
    }

    /**
     * Validate YYYY-MM-DD bounds in India Standard Time and enforce the inclusive day-range limit.
     *
     * @return array{0: string, 1: string}
     */
    private function parseDateRange(
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
        int $maxRangeDays,
    ): array {
        $rawStart = $startDate instanceof CarbonInterface ? $startDate->toDateString() : trim($startDate);
        $rawEnd = $endDate instanceof CarbonInterface ? $endDate->toDateString() : trim($endDate);

        Validator::make(
            ['start_date' => $rawStart, 'end_date' => $rawEnd],
            ['start_date' => ['bail', 'required', 'date_format:Y-m-d'], 'end_date' => ['bail', 'required', 'date_format:Y-m-d']],
            [
                'start_date.date_format' => __('From date must be in YYYY-MM-DD format.'),
                'end_date.date_format' => __('To date must be in YYYY-MM-DD format.'),
            ],
        )->validate();

        $start = CarbonImmutable::createFromFormat('!Y-m-d', $rawStart);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $rawEnd);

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

        $inclusiveDays = ((int) $start->diffInDays($end)) + 1;

        if ($inclusiveDays > $maxRangeDays) {
            $message = $maxRangeDays <= self::SCREEN_MAX_DAYS
                ? __('On-screen day book supports up to :days days. Use Excel export for longer date ranges (up to 1 year).', ['days' => $maxRangeDays])
                : __('Day book export range cannot exceed :days days (one academic year).', ['days' => $maxRangeDays]);

            throw ValidationException::withMessages([
                'end_date' => $message,
            ]);
        }

        return [$rawStart, $rawEnd];
    }
}
