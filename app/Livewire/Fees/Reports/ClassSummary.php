<?php

namespace App\Livewire\Fees\Reports;

use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetClassSummaryReport;
use App\Livewire\Fees\Reports\Concerns\InteractsWithFeeReports;
use App\Models\AcademicYear;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Class-wise summary tab: demand, concession, collection, and outstanding balance per class for one academic year.
 *
 * @phpstan-import-type ClassSummaryRow from GetClassSummaryReport
 * @phpstan-import-type ClassSummaryTotals from GetClassSummaryReport
 *
 * @phpstan-type ClassSummaryScreen array{
 *     academic_year_name: string,
 *     rows: list<ClassSummaryRow>,
 *     totals: ClassSummaryTotals,
 * }
 *
 * @property-read ClassSummaryScreen $classSummaryReport
 */
class ClassSummary extends Component
{
    use InteractsWithFeeReports;

    /** Class summary academic year ULID. Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $summaryYearId = '';

    /**
     * Keep a known academic year from the URL, otherwise use the current one.
     */
    public function mount(): void
    {
        $this->summaryYearId = $this->knownYearId($this->summaryYearId) ?? $this->defaultYearId();
    }

    /**
     * Normalize the academic year to one of the school's years.
     */
    public function updatedSummaryYearId(): void
    {
        $this->summaryYearId = $this->knownYearId($this->summaryYearId) ?? '';
        unset($this->classSummaryReport);
    }

    /**
     * Download the Class-wise Summary XLSX export.
     */
    public function exportClassSummary(ExportFeeReportXlsx $exporter): ?StreamedResponse
    {
        $actor = $this->actor();
        $year = $this->findYear($this->summaryYearId);

        if (! $year instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year to export.'));

            return null;
        }

        try {
            return $exporter->downloadClassSummary($actor, $year);
        } catch (ValidationException $exception) {
            return $this->exportFailed($exception, __('Unable to export class-wise summary.'));
        }
    }

    /**
     * Compute the Class-wise Summary report for the selected academic year.
     *
     * @return ClassSummaryScreen
     */
    #[Computed]
    public function classSummaryReport(): array
    {
        $year = $this->findYear($this->summaryYearId);

        if (! $year instanceof AcademicYear) {
            return [
                'academic_year_name' => '',
                'rows' => [],
                'totals' => [
                    'students_count' => 0,
                    'demanded_paise' => 0,
                    'concession_paise' => 0,
                    'net_demanded_paise' => 0,
                    'collected_paise' => 0,
                    'outstanding_paise' => 0,
                    'previous_years_paise' => 0,
                    'collection_percentage' => null,
                ],
            ];
        }

        return app(GetClassSummaryReport::class)->handle($this->actor(), $year);
    }

    /**
     * Render the Class-wise Summary tab.
     */
    public function render(): View
    {
        return view('livewire.fees.reports.class-summary');
    }
}
