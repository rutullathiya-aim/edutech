<?php

namespace App\Livewire\Fees\Reports;

use App\Enums\FeeReportTab;
use App\Models\AcademicYear;
use App\Models\FeeReceipt;
use App\Models\School;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tabbed shell for fee reports: day book, defaulters, class-wise summary, and head-wise collection.
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read bool $canCollectFees
 */
#[Title('Fee reports')]
class Index extends Component
{
    /**
     * Active tab slug kept in sync with the URL query string.
     *
     * Requires `history: false` while `#[Locked]` is present: `#[Url]` applies `?tab=` server-side during mount(),
     * whereas `history: true` pushes history entries that replay client updates against the locked property on Back/Forward.
     */
    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = FeeReportTab::DayBook->value;

    /** Tracks null lookups because Livewire's computed cache would otherwise re-query null within a request. */
    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Re-authorize viewing fee reports on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', FeeReceipt::class);
    }

    /**
     * Normalize the initial tab query parameter.
     */
    public function mount(): void
    {
        $this->activeTab = FeeReportTab::resolve($this->activeTab)->value;
    }

    /**
     * Switch the visible tab, falling back to the default tab for unknown or tampered input.
     *
     * Selecting the tab that is already open skips the re-render.
     */
    public function setTab(mixed $tab): void
    {
        $resolvedTab = FeeReportTab::resolve($tab)->value;

        if ($resolvedTab === $this->activeTab) {
            $this->skipRender();

            return;
        }

        $this->activeTab = $resolvedTab;
    }

    /**
     * Resolve the active tenant school.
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
     * Determine whether the signed-in user may collect payments, which shows the Collect fees button.
     */
    #[Computed]
    public function canCollectFees(): bool
    {
        return auth()->user()?->can('create', FeeReceipt::class) ?? false;
    }

    /**
     * Render the fee reports shell page.
     */
    public function render(): View
    {
        return view('livewire.fees.reports.index');
    }
}
