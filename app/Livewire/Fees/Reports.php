<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\Reports\ExportFeeReportXlsx;
use App\Actions\Fees\Reports\GetClassSummaryReport;
use App\Actions\Fees\Reports\GetDayBookReport;
use App\Actions\Fees\Reports\GetDefaultersReport;
use App\Models\AcademicYear;
use App\Models\FeeCharge;
use App\Models\FeeInstallment;
use App\Models\FeeReceipt;
use App\Models\Grade;
use App\Models\School;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * School fee reports: Day Book, Defaulters (with sensitive phone gating), and Class-wise Summary + XLSX exports.
 *
 * @property-read School $school
 * @property-read EloquentCollection<int, AcademicYear> $academicYears
 * @property-read EloquentCollection<int, Grade> $grades
 * @property-read EloquentCollection<int, Section> $defaultersSections
 * @property-read EloquentCollection<int, FeeInstallment> $defaultersInstallments
 * @property-read bool $canCollectFees
 * @property-read array<string, mixed> $dayBookReport
 * @property-read array<string, mixed> $defaultersReport
 * @property-read array<string, mixed> $classSummaryReport
 */
#[Title('Fee reports')]
class Reports extends Component
{
    use WithPagination;

    #[Url(as: 'tab', except: 'day-book')]
    public string $activeTab = 'day-book';

    #[Url(except: '')]
    public string $dayBookStart = '';

    #[Url(except: '')]
    public string $dayBookEnd = '';

    #[Url(except: '')]
    public string $defaultersYearId = '';

    #[Url(except: '')]
    public string $defaultersAsOfDate = '';

    #[Url(except: '')]
    public string $defaultersGradeId = '';

    #[Url(except: '')]
    public string $defaultersSectionId = '';

    #[Url(except: '')]
    public string $defaultersInstallmentId = '';

    #[Url(except: '')]
    public string $summaryYearId = '';

    /**
     * Authorize viewing fee reports and initialize sane date and academic-year defaults.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', FeeReceipt::class);

        $this->activeTab = in_array($this->activeTab, ['day-book', 'defaulters', 'class-summary'], true)
            ? $this->activeTab
            : 'day-book';

        $todayStr = $this->school->today()->toDateString();

        if ($this->dayBookStart === '') {
            $this->dayBookStart = $todayStr;
        }

        if ($this->dayBookEnd === '') {
            $this->dayBookEnd = $todayStr;
        }

        if ($this->defaultersAsOfDate === '') {
            $this->defaultersAsOfDate = $todayStr;
        }

        $defaultYear = $this->academicYears->firstWhere('is_current', true)
            ?? $this->academicYears->first();
        $defaultYearId = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';

        if ($this->defaultersYearId === '' || ! $this->academicYears->contains('id', $this->defaultersYearId)) {
            $this->defaultersYearId = $defaultYearId;
        }

        if ($this->summaryYearId === '' || ! $this->academicYears->contains('id', $this->summaryYearId)) {
            $this->summaryYearId = $defaultYearId;
        }
    }

    /**
     * Switch the visible report tab cleanly.
     */
    public function setTab(string $tab): void
    {
        if (in_array($tab, ['day-book', 'defaulters', 'class-summary'], true)) {
            $this->activeTab = $tab;
            $this->resetValidation();
        }
    }

    /**
     * Quick preset for Day Book to inspect today's receipts.
     */
    public function selectToday(): void
    {
        $todayStr = $this->school->today()->toDateString();
        $this->dayBookStart = $todayStr;
        $this->dayBookEnd = $todayStr;
        $this->resetValidation();
        $this->resetPage('activePage');
        $this->resetPage('cancelledPage');
        unset($this->dayBookReport);
    }

    /**
     * Quick preset for Day Book to inspect the current calendar month's receipts.
     */
    public function selectThisMonth(): void
    {
        $today = $this->school->today();
        $this->dayBookStart = $today->startOfMonth()->toDateString();
        $this->dayBookEnd = $today->toDateString();
        $this->resetValidation();
        $this->resetPage('activePage');
        $this->resetPage('cancelledPage');
        unset($this->dayBookReport);
    }

    /**
     * Reset Day Book pagination when the start date changes.
     */
    public function updatedDayBookStart(): void
    {
        $this->resetPage('activePage');
        $this->resetPage('cancelledPage');
        unset($this->dayBookReport);
    }

    /**
     * Reset Day Book pagination when the end date changes.
     */
    public function updatedDayBookEnd(): void
    {
        $this->resetPage('activePage');
        $this->resetPage('cancelledPage');
        unset($this->dayBookReport);
    }

    /**
     * Clear dependent section and instalment filters and pagination when Defaulters academic year changes.
     */
    public function updatedDefaultersYearId(): void
    {
        $this->defaultersSectionId = '';
        $this->defaultersInstallmentId = '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersSections, $this->defaultersInstallments, $this->defaultersReport);
    }

    /**
     * Clear section filter and pagination when Defaulters grade filter changes.
     */
    public function updatedDefaultersGradeId(): void
    {
        $this->defaultersSectionId = '';
        $this->resetPage('defaultersPage');
        unset($this->defaultersSections, $this->defaultersReport);
    }

    /**
     * Reset Defaulters pagination when the as-of date changes.
     */
    public function updatedDefaultersAsOfDate(): void
    {
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Reset Defaulters pagination when the section filter changes.
     */
    public function updatedDefaultersSectionId(): void
    {
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
    }

    /**
     * Reset Defaulters pagination when the instalment filter changes.
     */
    public function updatedDefaultersInstallmentId(): void
    {
        $this->resetPage('defaultersPage');
        unset($this->defaultersReport);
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
     * List school academic years newest first.
     *
     * @return EloquentCollection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): EloquentCollection
    {
        return AcademicYear::query()
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->get();
    }

    /**
     * List school grades ordered by sort order and name.
     *
     * @return EloquentCollection<int, Grade>
     */
    #[Computed]
    public function grades(): EloquentCollection
    {
        return Grade::query()
            ->active()
            ->ordered()
            ->orderBy('name')
            ->get();
    }

    /**
     * List sections matching the selected Defaulters year and optional grade.
     *
     * @return EloquentCollection<int, Section>
     */
    #[Computed]
    public function defaultersSections(): EloquentCollection
    {
        if ($this->defaultersYearId === '') {
            return new EloquentCollection;
        }

        return Section::query()
            ->where('academic_year_id', $this->defaultersYearId)
            ->when($this->defaultersGradeId !== '', fn ($query) => $query->where('grade_id', $this->defaultersGradeId))
            ->with('grade:id,name,sort_order')
            ->orderBy('name')
            ->get()
            ->sortBy(static fn (Section $section): string => sprintf('%05d-%s', $section->grade->sort_order, $section->name))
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
        if ($this->defaultersYearId === '') {
            return new EloquentCollection;
        }

        return FeeInstallment::query()
            ->where('academic_year_id', $this->defaultersYearId)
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
     * Compute the Day Book report safely, mapping range errors into Livewire validation state.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function dayBookReport(): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return $this->emptyDayBook();
        }

        try {
            return app(GetDayBookReport::class)->handle(
                actor: $actor,
                startDate: $this->dayBookStart,
                endDate: $this->dayBookEnd,
                maxRangeDays: GetDayBookReport::SCREEN_MAX_DAYS,
                perPage: GetDayBookReport::DEFAULT_PER_PAGE,
                activePage: $this->getPage('activePage'),
                cancelledPage: $this->getPage('cancelledPage'),
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'start_date' => 'dayBookStart',
                    'end_date' => 'dayBookEnd',
                    default => $key,
                };

                foreach ($messages as $message) {
                    $this->addError($targetKey, $message);
                }
            }

            return $this->emptyDayBook();
        }
    }

    /**
     * Compute the Defaulters report safely for the selected filters.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function defaultersReport(): array
    {
        $actor = auth()->user();
        $year = $this->defaultersYearId !== '' ? AcademicYear::query()->find($this->defaultersYearId) : null;

        if (! $actor instanceof User || ! $year instanceof AcademicYear) {
            return $this->emptyDefaulters($actor);
        }

        $grade = $this->defaultersGradeId !== '' ? Grade::query()->find($this->defaultersGradeId) : null;
        $section = $this->defaultersSectionId !== '' ? Section::query()->find($this->defaultersSectionId) : null;
        $installment = $this->defaultersInstallmentId !== '' ? FeeInstallment::query()->find($this->defaultersInstallmentId) : null;

        try {
            return app(GetDefaultersReport::class)->handle(
                actor: $actor,
                academicYear: $year,
                asOfDate: $this->defaultersAsOfDate,
                grade: $grade,
                section: $section,
                installment: $installment,
                perPage: GetDefaultersReport::DEFAULT_PER_PAGE,
                page: $this->getPage('defaultersPage'),
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'as_of_date' => 'defaultersAsOfDate',
                    'section_id' => 'defaultersSectionId',
                    'fee_installment_id' => 'defaultersInstallmentId',
                    default => $key,
                };

                foreach ($messages as $message) {
                    $this->addError($targetKey, $message);
                }
            }

            return $this->emptyDefaulters($actor);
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
        $actor = auth()->user();
        $year = $this->summaryYearId !== '' ? AcademicYear::query()->find($this->summaryYearId) : null;

        if (! $actor instanceof User || ! $year instanceof AcademicYear) {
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
                    'collection_percentage' => null,
                ],
            ];
        }

        return app(GetClassSummaryReport::class)->handle($actor, $year);
    }

    /**
     * Download the Day Book XLSX export.
     */
    public function exportDayBook(ExportFeeReportXlsx $exporter): ?StreamedResponse
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('viewAny', FeeReceipt::class);

        try {
            return $exporter->downloadDayBook($actor, $this->dayBookStart, $this->dayBookEnd);
        } catch (ValidationException $exception) {
            $firstMessage = collect($exception->errors())->flatten()->first();
            Flux::toast(variant: 'danger', text: is_string($firstMessage) ? $firstMessage : __('Unable to export day book.'));

            return null;
        }
    }

    /**
     * Download the Defaulters XLSX export.
     */
    public function exportDefaulters(ExportFeeReportXlsx $exporter): ?StreamedResponse
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('viewAny', FeeCharge::class);

        $year = AcademicYear::query()->findOrFail($this->defaultersYearId);
        $grade = $this->defaultersGradeId !== '' ? Grade::query()->findOrFail($this->defaultersGradeId) : null;
        $section = $this->defaultersSectionId !== '' ? Section::query()->findOrFail($this->defaultersSectionId) : null;
        $installment = $this->defaultersInstallmentId !== '' ? FeeInstallment::query()->findOrFail($this->defaultersInstallmentId) : null;

        try {
            return $exporter->downloadDefaulters($actor, $year, $this->defaultersAsOfDate, $grade, $section, $installment);
        } catch (ValidationException $exception) {
            $firstMessage = collect($exception->errors())->flatten()->first();
            Flux::toast(variant: 'danger', text: is_string($firstMessage) ? $firstMessage : __('Unable to export defaulters list.'));

            return null;
        }
    }

    /**
     * Download the Class-wise Summary XLSX export.
     */
    public function exportClassSummary(ExportFeeReportXlsx $exporter): ?StreamedResponse
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('viewAny', FeeCharge::class);

        $year = AcademicYear::query()->findOrFail($this->summaryYearId);

        try {
            return $exporter->downloadClassSummary($actor, $year);
        } catch (ValidationException $exception) {
            $firstMessage = collect($exception->errors())->flatten()->first();
            Flux::toast(variant: 'danger', text: is_string($firstMessage) ? $firstMessage : __('Unable to export class-wise summary.'));

            return null;
        }
    }

    /**
     * Return an empty fallback structure when Day Book validation fails in the UI.
     *
     * @return array<string, mixed>
     */
    private function emptyDayBook(): array
    {
        return [
            'start_date' => $this->dayBookStart,
            'end_date' => $this->dayBookEnd,
            'active_count' => 0,
            'total_collected_paise' => 0,
            'cancelled_count' => 0,
            'cancelled_total_paise' => 0,
            'by_mode' => [],
            'by_collector' => [],
            'active_receipts' => [],
            'active_paginator' => null,
            'cancelled_receipts' => [],
            'cancelled_paginator' => null,
        ];
    }

    /**
     * Return an empty fallback structure when Defaulters validation or setup is incomplete.
     *
     * @return array<string, mixed>
     */
    private function emptyDefaulters(?User $actor): array
    {
        return [
            'academic_year_name' => '',
            'as_of_date' => $this->defaultersAsOfDate,
            'can_view_guardian_phone' => $actor instanceof User && $actor->can('viewSensitive', Student::class),
            'defaulters_count' => 0,
            'total_outstanding_paise' => 0,
            'rows' => [],
            'paginator' => null,
        ];
    }

    public function render(): View
    {
        return view('livewire.fees.reports');
    }
}
