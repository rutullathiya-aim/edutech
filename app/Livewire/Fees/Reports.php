<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetClassSummaryReport;
use App\Actions\Fees\Reports\GetDayBookReport;
use App\Actions\Fees\Reports\GetDefaultersReport;
use App\Actions\Fees\Reports\GetHeadWiseCollectionReport;
use App\Enums\FeeReportTab;
use App\Models\AcademicYear;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * School fee reports: Day Book, Defaulters (with sensitive phone gating), Class-wise Summary and Head-wise Collection,
 * each with an XLSX export.
 *
 * Filters are typed mixed because they come from the query string and wire:model; the helpers below type them.
 * Report computeds never write to the error bag: they return their filter errors under an `errors` key.
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read EloquentCollection<int, AcademicYear> $academicYears
 * @property-read EloquentCollection<int, SchoolClass> $classes
 * @property-read EloquentCollection<int, Section> $defaultersSections
 * @property-read EloquentCollection<int, FeeInstallment> $defaultersInstallments
 * @property-read bool $canCollectFees
 * @property-read array<string, mixed> $dayBookReport
 * @property-read array<string, mixed> $defaultersReport
 * @property-read array<string, mixed> $classSummaryReport
 * @property-read array<string, mixed> $headWiseReport
 */
#[Title('Fee reports')]
class Reports extends Component
{
    use WithPagination;

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    private const array EMPTY_DAY_BOOK = [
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
        'errors' => [],
    ];

    private const array EMPTY_DEFAULTERS = [
        'academic_year_name' => '',
        'defaulters_count' => 0,
        'total_outstanding_paise' => 0,
        'total_previous_years_paise' => 0,
        'rows' => [],
        'paginator' => null,
        'errors' => [],
    ];

    private const array EMPTY_CLASS_SUMMARY = [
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

    private const array EMPTY_HEAD_WISE = [
        'rows' => [],
        'totals' => [
            'collected_paise' => 0,
            'refunded_paise' => 0,
            'net_paise' => 0,
        ],
        'errors' => [],
    ];

    /** Server-locked visible tab, kept in the URL; changed only through setTab(). */
    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = 'day-book';

    /** Day Book start date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $dayBookStart = '';

    /** Day Book end date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $dayBookEnd = '';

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

    /** Class summary academic year ULID. Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $summaryYearId = '';

    /** Head-wise collection start date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $headWiseStart = '';

    /** Head-wise collection end date (Y-m-d). Not locked because it is bound with wire:model.live. */
    #[Url(except: '')]
    public mixed $headWiseEnd = '';

    /**
     * Re-authorize viewing fee reports on every Livewire request, exports included.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', FeeReceipt::class);
    }

    /**
     * Normalize the URL filters and fill date and academic-year defaults.
     */
    public function mount(): void
    {
        $this->activeTab = FeeReportTab::resolve($this->activeTab)->value;

        $today = $this->school->today()->toDateString();
        $this->dayBookStart = $this->textFilter($this->dayBookStart) ?: $today;
        $this->dayBookEnd = $this->textFilter($this->dayBookEnd) ?: $today;
        $this->defaultersAsOfDate = $this->textFilter($this->defaultersAsOfDate) ?: $today;
        $this->headWiseStart = $this->textFilter($this->headWiseStart) ?: $this->school->today()->startOfMonth()->toDateString();
        $this->headWiseEnd = $this->textFilter($this->headWiseEnd) ?: $today;
        $this->defaultersClassId = $this->ulidFilter($this->defaultersClassId) ?? '';
        $this->defaultersSectionId = $this->ulidFilter($this->defaultersSectionId) ?? '';
        $this->defaultersInstallmentId = $this->ulidFilter($this->defaultersInstallmentId) ?? '';

        $defaultYear = $this->academicYears->firstWhere('is_current', true) ?? $this->academicYears->first();
        $defaultYearId = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';

        $this->defaultersYearId = $this->knownYearId($this->defaultersYearId) ?? $defaultYearId;
        $this->summaryYearId = $this->knownYearId($this->summaryYearId) ?? $defaultYearId;
    }

    /**
     * Reset Day Book pagination when the start date changes.
     */
    public function updatedDayBookStart(): void
    {
        $this->dayBookStart = $this->textFilter($this->dayBookStart);
        $this->resetDayBookPages();
    }

    /**
     * Reset Day Book pagination when the end date changes.
     */
    public function updatedDayBookEnd(): void
    {
        $this->dayBookEnd = $this->textFilter($this->dayBookEnd);
        $this->resetDayBookPages();
    }

    /**
     * Clear dependent section and instalment filters and pagination when the Defaulters academic year changes.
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
     * Clear the section filter and pagination when the Defaulters class filter changes.
     */
    public function updatedDefaultersClassId(): void
    {
        $this->defaultersClassId = $this->ulidFilter($this->defaultersClassId) ?? '';
        $this->defaultersSectionId = '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersSections, $this->defaultersReport);
    }

    /**
     * Reset Defaulters pagination when the as-of date changes.
     */
    public function updatedDefaultersAsOfDate(): void
    {
        $this->defaultersAsOfDate = $this->textFilter($this->defaultersAsOfDate);
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Reset Defaulters pagination when the section filter changes.
     */
    public function updatedDefaultersSectionId(): void
    {
        $this->defaultersSectionId = $this->ulidFilter($this->defaultersSectionId) ?? '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Reset Defaulters pagination when the instalment filter changes.
     */
    public function updatedDefaultersInstallmentId(): void
    {
        $this->defaultersInstallmentId = $this->ulidFilter($this->defaultersInstallmentId) ?? '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Normalize the class summary year to one of the school's years.
     */
    public function updatedSummaryYearId(): void
    {
        $this->summaryYearId = $this->knownYearId($this->summaryYearId) ?? '';
        unset($this->classSummaryReport);
    }

    /**
     * Normalize the head-wise start date and drop the cached report.
     */
    public function updatedHeadWiseStart(): void
    {
        $this->headWiseStart = $this->textFilter($this->headWiseStart);
        unset($this->headWiseReport);
    }

    /**
     * Normalize the head-wise end date and drop the cached report.
     */
    public function updatedHeadWiseEnd(): void
    {
        $this->headWiseEnd = $this->textFilter($this->headWiseEnd);
        unset($this->headWiseReport);
    }

    /**
     * Quick preset for the head-wise report: the current calendar month to date.
     */
    public function selectHeadWiseThisMonth(): void
    {
        $today = $this->school->today();
        $this->headWiseStart = $today->startOfMonth()->toDateString();
        $this->headWiseEnd = $today->toDateString();
        unset($this->headWiseReport);
    }

    /**
     * Quick preset for the head-wise report: the current academic year from its first day to today.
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
     * Switch the visible report tab.
     */
    public function setTab(mixed $tab): void
    {
        $this->activeTab = FeeReportTab::resolve($tab)->value;
    }

    /**
     * Quick preset for Day Book to inspect today's receipts.
     */
    public function selectToday(): void
    {
        $today = $this->school->today()->toDateString();
        $this->dayBookStart = $today;
        $this->dayBookEnd = $today;
        $this->resetDayBookPages();
    }

    /**
     * Quick preset for Day Book to inspect the current calendar month's receipts.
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
     * Resolve the current tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Load the current academic year for the header, caching null lookups within the request.
     */
    #[Computed]
    public function currentAcademicYear(): ?AcademicYear
    {
        if (! $this->currentAcademicYearLoaded) {
            $this->resolvedCurrentAcademicYear = AcademicYear::query()
                ->current()
                ->first(['id', 'name']);
            $this->currentAcademicYearLoaded = true;
        }

        return $this->resolvedCurrentAcademicYear;
    }

    /**
     * List school academic years, current first, then newest.
     *
     * @return EloquentCollection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): EloquentCollection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'is_current', 'starts_on'])
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->get();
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
     * List sections matching the selected Defaulters year and optional class.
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
     * List fee instalments configured for the selected Defaulters year.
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
     * Determine whether the signed-in user may collect payments from quick-action links.
     */
    #[Computed]
    public function canCollectFees(): bool
    {
        return auth()->user()?->can('create', FeeReceipt::class) ?? false;
    }

    /**
     * Compute the Day Book report, returning range errors under `errors` keyed by filter property.
     *
     * @return array<string, mixed>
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
                perPage: GetDayBookReport::DEFAULT_PER_PAGE,
                activePage: $this->getPage('activePage'),
                cancelledPage: $this->getPage('cancelledPage'),
            ), 'errors' => []];
        } catch (ValidationException $exception) {
            return [
                ...self::EMPTY_DAY_BOOK,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'errors' => $this->firstErrors($exception, [
                    'start_date' => 'dayBookStart',
                    'end_date' => 'dayBookEnd',
                ], 'dayBookStart'),
            ];
        }
    }

    /**
     * Compute the Defaulters report for the selected filters, returning filter errors under `errors`.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function defaultersReport(): array
    {
        $actor = $this->actor();
        $asOfDate = $this->textFilter($this->defaultersAsOfDate);
        $filters = $this->defaultersFilters();
        $empty = [
            ...self::EMPTY_DEFAULTERS,
            'as_of_date' => $asOfDate,
            'can_view_guardian_phone' => $actor->can('viewSensitive', Student::class),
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
                perPage: GetDefaultersReport::DEFAULT_PER_PAGE,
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
     * Compute the Class-wise Summary report for the selected academic year.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function classSummaryReport(): array
    {
        $year = $this->findYear($this->summaryYearId);

        if (! $year instanceof AcademicYear) {
            return self::EMPTY_CLASS_SUMMARY;
        }

        return app(GetClassSummaryReport::class)->handle($this->actor(), $year);
    }

    /**
     * Compute the Head-wise Collection report, returning range errors under `errors` keyed by filter property.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function headWiseReport(): array
    {
        try {
            return [...app(GetHeadWiseCollectionReport::class)->handle(
                $this->actor(),
                $this->textFilter($this->headWiseStart),
                $this->textFilter($this->headWiseEnd),
            ), 'errors' => []];
        } catch (ValidationException $exception) {
            return [...self::EMPTY_HEAD_WISE, 'errors' => $this->firstErrors($exception, [
                'start_date' => 'headWiseStart',
                'end_date' => 'headWiseEnd',
            ], 'headWiseStart')];
        }
    }

    /**
     * Render the fee reports screen.
     */
    public function render(): View
    {
        return view('livewire.fees.reports');
    }

    /**
     * Resolve the signed-in user or abort.
     */
    private function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Read a text filter, treating anything that is not a string as empty.
     */
    private function textFilter(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Read a ULID filter, or null when it is blank or malformed.
     */
    private function ulidFilter(mixed $value): ?string
    {
        $text = $this->textFilter($value);

        return Str::isUlid($text) ? $text : null;
    }

    /**
     * Return the ULID when it names one of the school's academic years, else null.
     */
    private function knownYearId(mixed $value): ?string
    {
        $yearId = $this->ulidFilter($value);

        return $yearId !== null && $this->academicYears->contains('id', $yearId) ? $yearId : null;
    }

    /**
     * Load the full academic year a filter names, or null when it is missing.
     */
    private function findYear(mixed $value): ?AcademicYear
    {
        $yearId = $this->ulidFilter($value);

        return $yearId !== null ? AcademicYear::query()->find($yearId) : null;
    }

    /**
     * Resolve the Defaulters filters to models, dropping any that no longer exist.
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

    /**
     * Map an action's validation errors to the first message per filter property.
     *
     * @param  array<string, string>  $fieldMap
     * @return array<string, string>
     */
    private function firstErrors(ValidationException $exception, array $fieldMap, string $fallbackField): array
    {
        $errors = [];

        foreach ($exception->errors() as $key => $messages) {
            $field = $fieldMap[$key] ?? $fallbackField;
            $errors[$field] ??= (string) ($messages[0] ?? '');
        }

        return $errors;
    }

    /**
     * Report a failed export with a toast.
     */
    private function exportFailed(ValidationException $exception, string $fallbackMessage): null
    {
        $firstMessage = collect($exception->errors())->flatten()->first();
        Flux::toast(variant: 'danger', text: is_string($firstMessage) ? $firstMessage : $fallbackMessage);

        return null;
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
