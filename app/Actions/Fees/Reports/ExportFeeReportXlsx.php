<?php

namespace App\Actions\Fees\Reports;

use App\Models\AcademicYear;
use App\Models\FeeInstallment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Support\IndianDate;
use App\Support\Money;
use App\Support\Spreadsheet;
use App\Support\SpreadsheetCell;
use App\Tenant\CurrentSchool;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ExportFeeReportXlsx
{
    /**
     * Maximum fee report XLSX downloads allowed per staff member per school within one hour.
     */
    public const int HOURLY_LIMIT = 30;

    /**
     * Build the per-school, per-user rate limiter key for fee report XLSX exports.
     */
    public static function rateLimitKey(string $schoolId, string $userId): string
    {
        return "fee-report-export:{$schoolId}:{$userId}";
    }

    public function __construct(
        private readonly GetDayBookReport $getDayBookReport,
        private readonly GetDefaultersReport $getDefaultersReport,
        private readonly GetClassSummaryReport $getClassSummaryReport,
        private readonly GetHeadWiseCollectionReport $getHeadWiseCollectionReport,
    ) {}

    /**
     * Build a temporary XLSX file for the Day Book report using formula escaping and per-user rate limiting.
     */
    public function buildDayBookTempFile(
        User $actor,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): string {
        $school = CurrentSchool::getOrFail();
        $this->ensureWithinRateLimit($school->id, $actor->id);
        $report = $this->getDayBookReport->forExport($actor, $startDate, $endDate);

        return $this->writeTempWorkbook(
            actor: $actor,
            tempPrefix: 'fee-day-book',
            sheetTitle: 'Day book',
            populate: static function (Writer $writer) use ($school, $report): void {
                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                    "{$school->name} — Fee Day Book (".IndianDate::format($report['start_date']).' to '.IndianDate::format($report['end_date']).')',
                ])));

                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                    'Receipt No',
                    'Date',
                    'Student',
                    'Adm. No',
                    'Class',
                    'Academic Year',
                    'Mode',
                    'Reference',
                    'Collected By',
                    'Amount',
                    'Status',
                    'Cancel Reason',
                ])));

                foreach ($report['active_cursor'] as $receipt) {
                    $writer->addRow(Row::fromValues([
                        SpreadsheetCell::escapeFormula($receipt['receipt_number_formatted']),
                        IndianDate::format($receipt['paid_on']),
                        SpreadsheetCell::escapeFormula($receipt['student_name']),
                        SpreadsheetCell::escapeFormula($receipt['admission_no']),
                        SpreadsheetCell::escapeFormula("{$receipt['class_name']} - {$receipt['section_name']}"),
                        SpreadsheetCell::escapeFormula($receipt['academic_year_name']),
                        SpreadsheetCell::escapeFormula($receipt['payment_mode_label']),
                        SpreadsheetCell::escapeFormula($receipt['reference'] ?? ''),
                        SpreadsheetCell::escapeFormula($receipt['collector_name']),
                        Money::format($receipt['amount_paise']),
                        'Active',
                        '',
                    ]));
                }

                $writer->addRow(Row::fromValues([
                    SpreadsheetCell::escapeFormula("Total Active Receipts ({$report['active_count']})"),
                    '', '', '', '', '', '', '', '',
                    Money::format($report['total_collected_paise']),
                    '',
                    '',
                ]));

                $writer->addRow(Row::fromValues([]));
                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow(['Totals by Mode (Active Only)', 'Receipts', 'Amount'])));

                foreach ($report['by_mode'] as $modeRow) {
                    $writer->addRow(Row::fromValues([
                        SpreadsheetCell::escapeFormula($modeRow['label']),
                        $modeRow['count'],
                        Money::format($modeRow['total_paise']),
                    ]));
                }

                $writer->addRow(Row::fromValues([]));
                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow(['Totals by Collector (Active Only)', 'Receipts', 'Amount'])));

                foreach ($report['by_collector'] as $collectorRow) {
                    $writer->addRow(Row::fromValues([
                        SpreadsheetCell::escapeFormula($collectorRow['collector_name']),
                        $collectorRow['count'],
                        Money::format($collectorRow['total_paise']),
                    ]));
                }

                if ($report['refund_count'] > 0) {
                    $writer->addRow(Row::fromValues([]));
                    $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                        "Refunds Paid ({$report['refund_count']})",
                    ])));
                    $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow(['Voucher No', 'Date', 'Student', 'Adm. No', 'Class', 'Mode', 'Reason', 'Recorded By', 'Amount'])));

                    foreach ($report['refunds'] as $refundRow) {
                        $writer->addRow(Row::fromValues([
                            SpreadsheetCell::escapeFormula($refundRow['refund_number_formatted']),
                            IndianDate::format($refundRow['refunded_on']),
                            SpreadsheetCell::escapeFormula($refundRow['student_name']),
                            SpreadsheetCell::escapeFormula($refundRow['admission_no']),
                            SpreadsheetCell::escapeFormula("{$refundRow['class_name']} - {$refundRow['section_name']}"),
                            SpreadsheetCell::escapeFormula($refundRow['payment_mode_label']),
                            SpreadsheetCell::escapeFormula($refundRow['reason']),
                            SpreadsheetCell::escapeFormula($refundRow['refunded_by_name']),
                            Money::format($refundRow['amount_paise']),
                        ]));
                    }

                    $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow(['Total Refunded', '', '', '', '', '', '', '', Money::format($report['total_refunded_paise'])])));
                    $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow(['Net Collection (Collected − Refunded)', '', '', '', '', '', '', '', Money::format($report['net_collected_paise'])])));
                }

                if ($report['cancelled_count'] > 0) {
                    $writer->addRow(Row::fromValues([]));
                    $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                        "Cancelled Receipts (Excluded from Totals — {$report['cancelled_count']})",
                    ])));

                    foreach ($report['cancelled_cursor'] as $cancelled) {
                        $writer->addRow(Row::fromValues([
                            SpreadsheetCell::escapeFormula($cancelled['receipt_number_formatted']),
                            IndianDate::format($cancelled['paid_on']),
                            SpreadsheetCell::escapeFormula($cancelled['student_name']),
                            SpreadsheetCell::escapeFormula($cancelled['admission_no']),
                            SpreadsheetCell::escapeFormula("{$cancelled['class_name']} - {$cancelled['section_name']}"),
                            SpreadsheetCell::escapeFormula($cancelled['academic_year_name']),
                            SpreadsheetCell::escapeFormula($cancelled['payment_mode_label']),
                            '',
                            SpreadsheetCell::escapeFormula($cancelled['collector_name']),
                            Money::format($cancelled['amount_paise']),
                            'Cancelled',
                            SpreadsheetCell::escapeFormula($cancelled['cancel_reason'] ?? ''),
                        ]));
                    }
                }
            },
        );
    }

    /**
     * Stream the Day Book XLSX download and remove the temporary file afterwards.
     */
    public function downloadDayBook(
        User $actor,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): StreamedResponse {
        $school = CurrentSchool::getOrFail();
        $tempPath = $this->buildDayBookTempFile($actor, $startDate, $endDate);
        $startStr = $startDate instanceof CarbonInterface ? $startDate->toDateString() : trim($startDate);
        $endStr = $endDate instanceof CarbonInterface ? $endDate->toDateString() : trim($endDate);
        $slug = Str::slug($school->name) ?: 'school';

        return $this->streamTempFile($tempPath, "{$slug}-fee-day-book-{$startStr}-to-{$endStr}.xlsx");
    }

    /**
     * Build a temporary XLSX file for the Defaulters report, gating guardian phone visibility cleanly.
     */
    public function buildDefaultersTempFile(
        User $actor,
        AcademicYear $academicYear,
        CarbonInterface|string $asOfDate,
        ?SchoolClass $schoolClass = null,
        ?Section $section = null,
        ?FeeInstallment $installment = null,
    ): string {
        $school = CurrentSchool::getOrFail();
        $this->ensureWithinRateLimit($school->id, $actor->id);
        $report = $this->getDefaultersReport->handle(
            actor: $actor,
            academicYear: $academicYear,
            asOfDate: $asOfDate,
            schoolClass: $schoolClass,
            section: $section,
            installment: $installment,
            perPage: null,
        );

        return $this->writeTempWorkbook(
            actor: $actor,
            tempPrefix: 'fee-defaulters',
            sheetTitle: 'Defaulters',
            populate: static function (Writer $writer) use ($school, $report): void {
                $includePhone = $report['can_view_guardian_phone'];

                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                    "{$school->name} — Fee Defaulters ({$report['academic_year_name']}) · Due by ".IndianDate::format($report['as_of_date']).', still unpaid',
                ])));

                $headers = [
                    'Adm. No',
                    'Student',
                    'Class',
                    'Guardian',
                ];

                if ($includePhone) {
                    $headers[] = 'Guardian Phone';
                }

                array_push($headers, 'Due Items', 'Earliest Due Date', 'Days Overdue', 'Demanded', 'Concession', 'Paid', 'Outstanding', 'Of Which Previous Years');
                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow($headers)));

                foreach ($report['rows'] as $row) {
                    $cells = [
                        SpreadsheetCell::escapeFormula($row['admission_no']),
                        SpreadsheetCell::escapeFormula($row['student_name']),
                        SpreadsheetCell::escapeFormula("{$row['class_name']} - {$row['section_name']}"),
                        SpreadsheetCell::escapeFormula($row['guardian_name'] ?? '—'),
                    ];

                    if ($includePhone) {
                        $cells[] = SpreadsheetCell::escapeFormula($row['guardian_mobile'] ?? '—');
                    }

                    array_push(
                        $cells,
                        SpreadsheetCell::escapeFormula($row['due_items_label']),
                        IndianDate::format($row['earliest_due_date']),
                        $row['days_overdue'],
                        Money::format($row['demanded_paise']),
                        Money::format($row['concession_paise']),
                        Money::format($row['paid_paise']),
                        Money::format($row['outstanding_paise']),
                        Money::format($row['previous_years_paise']),
                    );

                    $writer->addRow(Row::fromValues($cells));
                }

                $footer = [
                    SpreadsheetCell::escapeFormula("Total Defaulters ({$report['defaulters_count']})"),
                    '', '', '',
                ];

                if ($includePhone) {
                    $footer[] = '';
                }

                array_push($footer, '', '', '', '', '', '', Money::format($report['total_outstanding_paise']), Money::format($report['total_previous_years_paise']));
                $writer->addRow(Row::fromValues($footer));
            },
        );
    }

    /**
     * Stream the Defaulters XLSX download and remove the temporary file afterwards.
     */
    public function downloadDefaulters(
        User $actor,
        AcademicYear $academicYear,
        CarbonInterface|string $asOfDate,
        ?SchoolClass $schoolClass = null,
        ?Section $section = null,
        ?FeeInstallment $installment = null,
    ): StreamedResponse {
        $school = CurrentSchool::getOrFail();
        $tempPath = $this->buildDefaultersTempFile($actor, $academicYear, $asOfDate, $schoolClass, $section, $installment);
        $asOfStr = $asOfDate instanceof CarbonInterface ? $asOfDate->toDateString() : trim($asOfDate);
        $slug = Str::slug($school->name) ?: 'school';

        return $this->streamTempFile($tempPath, "{$slug}-fee-defaulters-{$asOfStr}.xlsx");
    }

    /**
     * Build a temporary XLSX file for the Class-wise Summary report.
     */
    public function buildClassSummaryTempFile(User $actor, AcademicYear $academicYear): string
    {
        $school = CurrentSchool::getOrFail();
        $this->ensureWithinRateLimit($school->id, $actor->id);
        $report = $this->getClassSummaryReport->handle($actor, $academicYear);

        return $this->writeTempWorkbook(
            actor: $actor,
            tempPrefix: 'fee-class-summary',
            sheetTitle: 'Class summary',
            populate: static function (Writer $writer) use ($school, $report): void {
                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                    "{$school->name} — Class-wise Fee Summary ({$report['academic_year_name']})",
                ])));

                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                    'Class',
                    'Billed Students',
                    'Demanded',
                    'Concession',
                    'Collected',
                    'Outstanding',
                    'Collection %',
                    "Previous Years' Dues",
                ])));

                foreach ($report['rows'] as $row) {
                    $writer->addRow(Row::fromValues([
                        SpreadsheetCell::escapeFormula($row['class_name']),
                        $row['students_count'],
                        Money::format($row['demanded_paise']),
                        Money::format($row['concession_paise']),
                        Money::format($row['collected_paise']),
                        Money::format($row['outstanding_paise']),
                        $row['collection_percentage'] ?? '',
                        Money::format($row['previous_years_paise']),
                    ]));
                }

                $totals = $report['totals'];
                $writer->addRow(Row::fromValues([
                    SpreadsheetCell::escapeFormula('Total'),
                    $totals['students_count'],
                    Money::format($totals['demanded_paise']),
                    Money::format($totals['concession_paise']),
                    Money::format($totals['collected_paise']),
                    Money::format($totals['outstanding_paise']),
                    $totals['collection_percentage'] ?? '',
                    Money::format($totals['previous_years_paise']),
                ]));
            },
        );
    }

    /**
     * Stream the Class-wise Summary XLSX download and remove the temporary file afterwards.
     */
    public function downloadClassSummary(User $actor, AcademicYear $academicYear): StreamedResponse
    {
        $school = CurrentSchool::getOrFail();
        $tempPath = $this->buildClassSummaryTempFile($actor, $academicYear);
        $slug = Str::slug($school->name) ?: 'school';
        $yearSlug = Str::slug($academicYear->name) ?: 'year';

        return $this->streamTempFile($tempPath, "{$slug}-fee-class-summary-{$yearSlug}.xlsx");
    }

    /**
     * Build a temporary XLSX file for the Head-wise Collection report.
     */
    public function buildHeadWiseTempFile(
        User $actor,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): string {
        $school = CurrentSchool::getOrFail();
        $this->ensureWithinRateLimit($school->id, $actor->id);
        $report = $this->getHeadWiseCollectionReport->handle($actor, $startDate, $endDate);

        return $this->writeTempWorkbook(
            actor: $actor,
            tempPrefix: 'fee-head-wise',
            sheetTitle: 'Head-wise collection',
            populate: static function (Writer $writer) use ($school, $report): void {
                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                    "{$school->name} — Head-wise Fee Collection (".IndianDate::format($report['start_date']).' to '.IndianDate::format($report['end_date']).')',
                ])));

                $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow([
                    'Fee Head',
                    'Code',
                    'Category',
                    'Receipts',
                    'Collected',
                    'Refunded',
                    'Net',
                ])));

                foreach ($report['rows'] as $row) {
                    $writer->addRow(Row::fromValues([
                        SpreadsheetCell::escapeFormula($row['fee_head_name']),
                        SpreadsheetCell::escapeFormula($row['fee_head_code']),
                        SpreadsheetCell::escapeFormula($row['category_label']),
                        $row['receipts_count'],
                        Money::format($row['collected_paise']),
                        Money::format($row['refunded_paise']),
                        Money::format($row['net_paise']),
                    ]));
                }

                $totals = $report['totals'];
                $writer->addRow(Row::fromValues([
                    SpreadsheetCell::escapeFormula('Total'),
                    '',
                    '',
                    '',
                    Money::format($totals['collected_paise']),
                    Money::format($totals['refunded_paise']),
                    Money::format($totals['net_paise']),
                ]));
            },
        );
    }

    /**
     * Stream the Head-wise Collection XLSX download and remove the temporary file afterwards.
     */
    public function downloadHeadWise(
        User $actor,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): StreamedResponse {
        $school = CurrentSchool::getOrFail();
        $tempPath = $this->buildHeadWiseTempFile($actor, $startDate, $endDate);
        $startStr = $startDate instanceof CarbonInterface ? $startDate->toDateString() : trim($startDate);
        $endStr = $endDate instanceof CarbonInterface ? $endDate->toDateString() : trim($endDate);
        $slug = Str::slug($school->name) ?: 'school';

        return $this->streamTempFile($tempPath, "{$slug}-fee-head-wise-{$startStr}-to-{$endStr}.xlsx");
    }

    /**
     * Reject rate-limited callers before executing heavy export report queries.
     *
     * @throws ValidationException
     */
    private function ensureWithinRateLimit(string $schoolId, string $actorId): string
    {
        $rateLimitKey = self::rateLimitKey($schoolId, $actorId);

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::HOURLY_LIMIT)) {
            $retryMinutes = max(1, (int) ceil(RateLimiter::availableIn($rateLimitKey) / 60));

            throw ValidationException::withMessages([
                'export' => __('Too many fee report exports. Try again in :minutes minute(s).', [
                    'minutes' => $retryMinutes,
                ]),
            ]);
        }

        return $rateLimitKey;
    }

    /**
     * Enforce hourly rate limiting and write a temporary XLSX file cleanly inside storage/app/private/tmp.
     *
     * @param  callable(Writer): void  $populate
     */
    private function writeTempWorkbook(
        User $actor,
        string $tempPrefix,
        string $sheetTitle,
        callable $populate,
    ): string {
        $school = CurrentSchool::getOrFail();
        $rateLimitKey = $this->ensureWithinRateLimit($school->id, $actor->id);

        RateLimiter::hit($rateLimitKey, 3600);

        $tempPath = Spreadsheet::allocateTempXlsxPath($tempPrefix);
        $writer = null;

        try {
            $writer = Spreadsheet::openXlsxWriter($tempPath, $sheetTitle);
            $populate($writer);
            $writer->close();
            $writer = null;

            return $tempPath;
        } catch (Throwable $exception) {
            if ($writer instanceof Writer) {
                try {
                    $writer->close();
                } catch (Throwable) {
                }
            }

            @unlink($tempPath);

            throw $exception;
        }
    }

    /**
     * Stream a temporary XLSX file response and delete the file immediately afterwards.
     */
    private function streamTempFile(string $tempPath, string $filename): StreamedResponse
    {
        return response()->streamDownload(static function () use ($tempPath): void {
            try {
                readfile($tempPath);
            } finally {
                @unlink($tempPath);
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
