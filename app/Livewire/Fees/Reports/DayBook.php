<?php

namespace App\Livewire\Fees\Reports;

use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetDayBookReport;
use App\Livewire\Fees\Reports\Concerns\InteractsWithFeeReports;
use App\Support\TablePageSize;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Day book tab: receipts, cancelled receipts, and refunds for a date range, with totals by payment mode and collector.
 *
 * Report computeds never write to the error bag: they return their filter errors under an `errors` key.
 *
 * @phpstan-import-type DayBookModeRow from GetDayBookReport
 * @phpstan-import-type DayBookCollectorRow from GetDayBookReport
 * @phpstan-import-type DayBookRefundRow from GetDayBookReport
 * @phpstan-import-type DayBookReceiptRow from GetDayBookReport
 * @phpstan-import-type DayBookCancelledRow from GetDayBookReport
 *
 * @phpstan-type DayBookScreen array{
 *     start_date: string,
 *     end_date: string,
 *     active_count: int,
 *     total_collected_paise: int,
 *     cancelled_count: int,
 *     cancelled_total_paise: int,
 *     by_mode: list<DayBookModeRow>,
 *     by_collector: list<DayBookCollectorRow>,
 *     refund_count: int,
 *     total_refunded_paise: int,
 *     net_collected_paise: int,
 *     refunds: list<DayBookRefundRow>,
 *     active_receipts: list<DayBookReceiptRow>,
 *     active_paginator: LengthAwarePaginator<int, array<string, mixed>>|null,
 *     cancelled_receipts: list<DayBookCancelledRow>,
 *     cancelled_paginator: LengthAwarePaginator<int, array<string, mixed>>|null,
 *     errors: array<string, string>,
 * }
 *
 * @property-read DayBookScreen $dayBookReport
 */
class DayBook extends Component
{
    use InteractsWithFeeReports;
    use WithPagination;

    /** Key the user's Day Book rows-per-page choice is saved under. */
    private const string PAGE_SIZE_KEY = 'fees.day_book';

    /** Day Book start date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $dayBookStart = '';

    /** Day Book end date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $dayBookEnd = '';

    /** Day Book rows per page, shared by the receipts and cancelled receipts tables. */
    #[Url(except: GetDayBookReport::DEFAULT_PER_PAGE)]
    public mixed $dayBookPerPage = GetDayBookReport::DEFAULT_PER_PAGE;

    /**
     * Normalize the URL filters and default both dates to today.
     */
    public function mount(): void
    {
        $today = $this->school->today()->toDateString();
        $this->dayBookStart = $this->textFilter($this->dayBookStart) ?: $today;
        $this->dayBookEnd = $this->textFilter($this->dayBookEnd) ?: $today;
        $this->dayBookPerPage = TablePageSize::initial($this->dayBookPerPage, self::PAGE_SIZE_KEY, GetDayBookReport::DEFAULT_PER_PAGE);
    }

    /**
     * Normalize the start date and reset Day Book pagination.
     */
    public function updatedDayBookStart(): void
    {
        $this->dayBookStart = $this->textFilter($this->dayBookStart);
        $this->resetDayBookPages();
    }

    /**
     * Normalize the end date and reset Day Book pagination.
     */
    public function updatedDayBookEnd(): void
    {
        $this->dayBookEnd = $this->textFilter($this->dayBookEnd);
        $this->resetDayBookPages();
    }

    /**
     * Keep only an offered Day Book page size and reset both Day Book paginators.
     */
    public function updatedDayBookPerPage(): void
    {
        $this->dayBookPerPage = TablePageSize::choose($this->dayBookPerPage, self::PAGE_SIZE_KEY, GetDayBookReport::DEFAULT_PER_PAGE);
        $this->resetDayBookPages();
    }

    /**
     * Quick preset to inspect today's receipts.
     */
    public function selectToday(): void
    {
        $today = $this->school->today()->toDateString();
        $this->dayBookStart = $today;
        $this->dayBookEnd = $today;
        $this->resetDayBookPages();
    }

    /**
     * Quick preset to inspect the current calendar month's receipts.
     */
    public function selectThisMonth(): void
    {
        $today = $this->school->today();
        $this->dayBookStart = $today->startOfMonth()->toDateString();
        $this->dayBookEnd = $today->toDateString();
        $this->resetDayBookPages();
    }

    /**
     * Download the Day Book XLSX export.
     */
    public function exportDayBook(ExportFeeReportXlsx $exporter): ?StreamedResponse
    {
        $actor = $this->actor();

        try {
            return $exporter->downloadDayBook($actor, $this->textFilter($this->dayBookStart), $this->textFilter($this->dayBookEnd));
        } catch (ValidationException $exception) {
            return $this->exportFailed($exception, __('Unable to export day book.'));
        }
    }

    /**
     * Compute the Day Book report, returning range errors under `errors` keyed by filter property.
     *
     * @return DayBookScreen
     */
    #[Computed]
    public function dayBookReport(): array
    {
        $startDate = $this->textFilter($this->dayBookStart);
        $endDate = $this->textFilter($this->dayBookEnd);

        try {
            return [...app(GetDayBookReport::class)->handle(
                actor: $this->actor(),
                startDate: $startDate,
                endDate: $endDate,
                maxRangeDays: GetDayBookReport::SCREEN_MAX_DAYS,
                perPage: TablePageSize::normalize($this->dayBookPerPage, GetDayBookReport::DEFAULT_PER_PAGE),
                activePage: $this->getPage('activePage'),
                cancelledPage: $this->getPage('cancelledPage'),
            ), 'errors' => []];
        } catch (ValidationException $exception) {
            return [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'active_count' => 0,
                'total_collected_paise' => 0,
                'cancelled_count' => 0,
                'cancelled_total_paise' => 0,
                'by_mode' => [],
                'by_collector' => [],
                'refund_count' => 0,
                'total_refunded_paise' => 0,
                'net_collected_paise' => 0,
                'refunds' => [],
                'active_receipts' => [],
                'active_paginator' => null,
                'cancelled_receipts' => [],
                'cancelled_paginator' => null,
                'errors' => $this->firstErrors($exception, [
                    'start_date' => 'dayBookStart',
                    'end_date' => 'dayBookEnd',
                ], 'dayBookStart'),
            ];
        }
    }

    /**
     * Render the Day Book tab.
     */
    public function render(): View
    {
        return view('livewire.fees.reports.day-book');
    }

    /**
     * Reset both Day Book paginators and drop the cached report.
     */
    private function resetDayBookPages(): void
    {
        $this->resetPage('activePage');
        $this->resetPage('cancelledPage');
        unset($this->dayBookReport);
    }
}
