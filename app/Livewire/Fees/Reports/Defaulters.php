<?php

namespace App\Livewire\Fees\Reports;

use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetDefaultersReport;
use App\Livewire\Fees\Reports\Concerns\InteractsWithFeeReports;
use App\Models\AcademicYear;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Support\TablePageSize;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Defaulters tab: students with unpaid dues as of a date, filtered by year, class, section, and instalment.
 *
 * Guardian phone numbers appear only for users allowed to see sensitive student data.
 * Report computeds never write to the error bag: they return their filter errors under an `errors` key.
 *
 * @phpstan-import-type DefaulterRow from GetDefaultersReport
 *
 * @phpstan-type DefaultersScreen array{
 *     academic_year_name: string,
 *     as_of_date: string,
 *     can_view_guardian_phone: bool,
 *     defaulters_count: int,
 *     total_outstanding_paise: int,
 *     total_previous_years_paise: int,
 *     rows: list<DefaulterRow>,
 *     paginator: LengthAwarePaginator<int, array<string, mixed>>|null,
 *     errors: array<string, string>,
 * }
 *
 * @property-read EloquentCollection<int, SchoolClass> $classes
 * @property-read EloquentCollection<int, Section> $defaultersSections
 * @property-read EloquentCollection<int, FeeInstallment> $defaultersInstallments
 * @property-read bool $canCollectFees
 * @property-read DefaultersScreen $defaultersReport
 */
class Defaulters extends Component
{
    use InteractsWithFeeReports;
    use WithPagination;

    /** Key the user's Defaulters rows-per-page choice is saved under. */
    private const string PAGE_SIZE_KEY = 'fees.defaulters';

    /** Defaulters academic year ULID. Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $defaultersYearId = '';

    /** Defaulters as-of date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $defaultersAsOfDate = '';

    /** Defaulters class ULID filter. Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $defaultersClassId = '';

    /** Defaulters section ULID filter. Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $defaultersSectionId = '';

    /** Defaulters instalment ULID filter. Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $defaultersInstallmentId = '';

    /** Defaulters rows per page, one of TablePageSize::OPTIONS. */
    #[Url(except: GetDefaultersReport::DEFAULT_PER_PAGE)]
    public mixed $defaultersPerPage = GetDefaultersReport::DEFAULT_PER_PAGE;

    /**
     * Normalize the URL filters, default the date to today and the year to the current one.
     */
    public function mount(): void
    {
        $this->defaultersAsOfDate = $this->textFilter($this->defaultersAsOfDate) ?: $this->school->today()->toDateString();
        $this->defaultersClassId = $this->ulidFilter($this->defaultersClassId) ?? '';
        $this->defaultersSectionId = $this->ulidFilter($this->defaultersSectionId) ?? '';
        $this->defaultersInstallmentId = $this->ulidFilter($this->defaultersInstallmentId) ?? '';
        $this->defaultersPerPage = TablePageSize::initial($this->defaultersPerPage, self::PAGE_SIZE_KEY, GetDefaultersReport::DEFAULT_PER_PAGE);
        $this->defaultersYearId = $this->knownYearId($this->defaultersYearId) ?? $this->defaultYearId();
    }

    /**
     * Keep only an offered page size and reset pagination.
     */
    public function updatedDefaultersPerPage(): void
    {
        $this->defaultersPerPage = TablePageSize::choose($this->defaultersPerPage, self::PAGE_SIZE_KEY, GetDefaultersReport::DEFAULT_PER_PAGE);
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Clear the dependent section and instalment filters and pagination when the academic year changes.
     */
    public function updatedDefaultersYearId(): void
    {
        $this->defaultersYearId = $this->knownYearId($this->defaultersYearId) ?? '';
        $this->defaultersSectionId = '';
        $this->defaultersInstallmentId = '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersSections, $this->defaultersInstallments, $this->defaultersReport);
    }

    /**
     * Clear the section filter and pagination when the class filter changes.
     */
    public function updatedDefaultersClassId(): void
    {
        $this->defaultersClassId = $this->ulidFilter($this->defaultersClassId) ?? '';
        $this->defaultersSectionId = '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersSections, $this->defaultersReport);
    }

    /**
     * Normalize the as-of date and reset pagination.
     */
    public function updatedDefaultersAsOfDate(): void
    {
        $this->defaultersAsOfDate = $this->textFilter($this->defaultersAsOfDate);
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Keep only a well-formed section ID and reset pagination.
     */
    public function updatedDefaultersSectionId(): void
    {
        $this->defaultersSectionId = $this->ulidFilter($this->defaultersSectionId) ?? '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Keep only a well-formed instalment ID and reset pagination.
     */
    public function updatedDefaultersInstallmentId(): void
    {
        $this->defaultersInstallmentId = $this->ulidFilter($this->defaultersInstallmentId) ?? '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Download the Defaulters XLSX export.
     */
    public function exportDefaulters(ExportFeeReportXlsx $exporter): ?StreamedResponse
    {
        $actor = $this->actor();
        $filters = $this->defaultersFilters();

        if (! $filters['year'] instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Select an academic year to export.'));

            return null;
        }

        try {
            return $exporter->downloadDefaulters(
                $actor,
                $filters['year'],
                $this->textFilter($this->defaultersAsOfDate),
                $filters['class'],
                $filters['section'],
                $filters['installment'],
            );
        } catch (ValidationException $exception) {
            return $this->exportFailed($exception, __('Unable to export defaulters list.'));
        }
    }

    /**
     * List active school classes ordered by sort order and name.
     *
     * @return EloquentCollection<int, SchoolClass>
     */
    #[Computed]
    public function classes(): EloquentCollection
    {
        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'sort_order'])
            ->active()
            ->ordered()
            ->orderBy('name')
            ->get();
    }

    /**
     * List sections matching the selected academic year and optional class.
     *
     * @return EloquentCollection<int, Section>
     */
    #[Computed]
    public function defaultersSections(): EloquentCollection
    {
        $yearId = $this->ulidFilter($this->defaultersYearId);

        if ($yearId === null) {
            return new EloquentCollection;
        }

        $classId = $this->ulidFilter($this->defaultersClassId);

        return Section::query()
            ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'name'])
            ->where('academic_year_id', $yearId)
            ->when($classId !== null, fn ($query) => $query->where('class_id', $classId))
            ->with('schoolClass:id,name,sort_order')
            ->orderBy('name')
            ->get()
            ->sortBy(static fn (Section $section): string => sprintf('%05d-%s', $section->schoolClass->sort_order, $section->name))
            ->values();
    }

    /**
     * List fee instalments configured for the selected academic year.
     *
     * @return EloquentCollection<int, FeeInstallment>
     */
    #[Computed]
    public function defaultersInstallments(): EloquentCollection
    {
        $yearId = $this->ulidFilter($this->defaultersYearId);

        if ($yearId === null) {
            return new EloquentCollection;
        }

        return FeeInstallment::query()
            ->select(['id', 'school_id', 'academic_year_id', 'name', 'due_date', 'sort_order'])
            ->where('academic_year_id', $yearId)
            ->ordered()
            ->get();
    }

    /**
     * Determine whether the signed-in user may collect payments, which shows a Collect link on each row.
     */
    #[Computed]
    public function canCollectFees(): bool
    {
        return auth()->user()?->can('create', FeeReceipt::class) ?? false;
    }

    /**
     * Compute the Defaulters report for the selected filters, returning filter errors under `errors`.
     *
     * @return DefaultersScreen
     */
    #[Computed]
    public function defaultersReport(): array
    {
        $actor = $this->actor();
        $asOfDate = $this->textFilter($this->defaultersAsOfDate);
        $filters = $this->defaultersFilters();
        $empty = [
            'academic_year_name' => '',
            'as_of_date' => $asOfDate,
            'can_view_guardian_phone' => $actor->can('viewSensitive', Student::class),
            'defaulters_count' => 0,
            'total_outstanding_paise' => 0,
            'total_previous_years_paise' => 0,
            'rows' => [],
            'paginator' => null,
            'errors' => [],
        ];

        if (! $filters['year'] instanceof AcademicYear) {
            return $empty;
        }

        try {
            return [...app(GetDefaultersReport::class)->handle(
                actor: $actor,
                academicYear: $filters['year'],
                asOfDate: $asOfDate,
                schoolClass: $filters['class'],
                section: $filters['section'],
                installment: $filters['installment'],
                perPage: TablePageSize::normalize($this->defaultersPerPage, GetDefaultersReport::DEFAULT_PER_PAGE),
                page: $this->getPage('defaultersPage'),
            ), 'errors' => []];
        } catch (ValidationException $exception) {
            return [...$empty, 'errors' => $this->firstErrors($exception, [
                'as_of_date' => 'defaultersAsOfDate',
                'section_id' => 'defaultersSectionId',
                'fee_installment_id' => 'defaultersInstallmentId',
            ], 'defaultersAsOfDate')];
        }
    }

    /**
     * Render the Defaulters tab.
     */
    public function render(): View
    {
        return view('livewire.fees.reports.defaulters');
    }

    /**
     * Resolve the filters to models, dropping any that no longer exist.
     *
     * @return array{year: AcademicYear|null, class: SchoolClass|null, section: Section|null, installment: FeeInstallment|null}
     */
    private function defaultersFilters(): array
    {
        $classId = $this->ulidFilter($this->defaultersClassId);
        $sectionId = $this->ulidFilter($this->defaultersSectionId);
        $installmentId = $this->ulidFilter($this->defaultersInstallmentId);

        return [
            'year' => $this->findYear($this->defaultersYearId),
            'class' => $classId !== null ? SchoolClass::query()->find($classId) : null,
            'section' => $sectionId !== null ? Section::query()->find($sectionId) : null,
            'installment' => $installmentId !== null ? FeeInstallment::query()->find($installmentId) : null,
        ];
    }
}
