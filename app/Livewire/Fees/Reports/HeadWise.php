<?php

namespace App\Livewire\Fees\Reports;

use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetHeadWiseCollectionReport;
use App\Livewire\Fees\Reports\Concerns\InteractsWithFeeReports;
use App\Models\AcademicYear;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Head-wise collection tab: money collected and refunded per fee head for a date range.
 *
 * Report computeds never write to the error bag: they return their filter errors under an `errors` key.
 *
 * @phpstan-import-type HeadWiseRow from GetHeadWiseCollectionReport
 * @phpstan-import-type HeadWiseTotals from GetHeadWiseCollectionReport
 *
 * @phpstan-type HeadWiseScreen array{
 *     rows: list<HeadWiseRow>,
 *     totals: HeadWiseTotals,
 *     errors: array<string, string>,
 * }
 *
 * @property-read HeadWiseScreen $headWiseReport
 */
class HeadWise extends Component
{
    use InteractsWithFeeReports;

    /** Head-wise collection start date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $headWiseStart = '';

    /** Head-wise collection end date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $headWiseEnd = '';

    /**
     * Normalize the URL dates, defaulting to the current month up to today.
     */
    public function mount(): void
    {
        $today = $this->school->today();
        $this->headWiseStart = $this->textFilter($this->headWiseStart) ?: $today->startOfMonth()->toDateString();
        $this->headWiseEnd = $this->textFilter($this->headWiseEnd) ?: $today->toDateString();
    }

    /**
     * Normalize the start date and drop the cached report.
     */
    public function updatedHeadWiseStart(): void
    {
        $this->headWiseStart = $this->textFilter($this->headWiseStart);
        unset($this->headWiseReport);
    }

    /**
     * Normalize the end date and drop the cached report.
     */
    public function updatedHeadWiseEnd(): void
    {
        $this->headWiseEnd = $this->textFilter($this->headWiseEnd);
        unset($this->headWiseReport);
    }

    /**
     * Quick preset: the current calendar month to date.
     */
    public function selectHeadWiseThisMonth(): void
    {
        $today = $this->school->today();
        $this->headWiseStart = $today->startOfMonth()->toDateString();
        $this->headWiseEnd = $today->toDateString();
        unset($this->headWiseReport);
    }

    /**
     * Quick preset: the current academic year from its first day to today.
     */
    public function selectHeadWiseYearToDate(): void
    {
        $today = $this->school->today();
        $currentYear = $this->academicYears->firstWhere('is_current', true);
        $start = $currentYear instanceof AcademicYear ? $currentYear->starts_on : $today->startOfMonth();

        $this->headWiseStart = $start->toDateString();
        $this->headWiseEnd = $today->toDateString();
        unset($this->headWiseReport);
    }

    /**
     * Download the Head-wise Collection XLSX export.
     */
    public function exportHeadWise(ExportFeeReportXlsx $exporter): ?StreamedResponse
    {
        $actor = $this->actor();

        try {
            return $exporter->downloadHeadWise($actor, $this->textFilter($this->headWiseStart), $this->textFilter($this->headWiseEnd));
        } catch (ValidationException $exception) {
            return $this->exportFailed($exception, __('Unable to export head-wise collection.'));
        }
    }

    /**
     * Compute the Head-wise Collection report, returning range errors under `errors` keyed by filter property.
     *
     * @return HeadWiseScreen
     */
    #[Computed]
    public function headWiseReport(): array
    {
        try {
            $report = app(GetHeadWiseCollectionReport::class)->handle(
                $this->actor(),
                $this->textFilter($this->headWiseStart),
                $this->textFilter($this->headWiseEnd),
            );

            return ['rows' => $report['rows'], 'totals' => $report['totals'], 'errors' => []];
        } catch (ValidationException $exception) {
            return [
                'rows' => [],
                'totals' => ['collected_paise' => 0, 'refunded_paise' => 0, 'net_paise' => 0],
                'errors' => $this->firstErrors($exception, [
                    'start_date' => 'headWiseStart',
                    'end_date' => 'headWiseEnd',
                ], 'headWiseStart'),
            ];
        }
    }

    /**
     * Render the Head-wise Collection tab.
     */
    public function render(): View
    {
        return view('livewire.fees.reports.head-wise');
    }
}
