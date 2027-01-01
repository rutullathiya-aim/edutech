<?php

namespace App\Livewire\Academics;

use App\Enums\AcademicsTab;
use App\Livewire\Academics\AcademicYears\AcademicYearFormModal;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tabbed shell for school-level academics modules.
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read list<AcademicsTab> $visibleTabs
 */
#[Title('Academics')]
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
    public string $activeTab = AcademicsTab::AcademicYears->value;

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Track whether hydrate() rewrote a revoked tab so setTab() still renders the fallback tab.
     */
    private bool $tabRevalidatedInHydrate = false;

    /**
     * Enforce tab group authorization on every Livewire lifecycle request.
     */
    public function boot(): void
    {
        $this->authorize(AcademicsTab::ABILITY);
    }

    /**
     * Normalize the initial tab query parameter against the tabs this user may open.
     */
    public function mount(): void
    {
        $this->activeTab = $this->resolveVisibleTab($this->activeTab)->value;
    }

    /**
     * Re-validate the active tab on subsequent requests in case permissions were revoked mid-session.
     */
    public function hydrate(): void
    {
        $resolvedTab = $this->resolveVisibleTab($this->activeTab)->value;

        if ($resolvedTab !== $this->activeTab) {
            $this->tabRevalidatedInHydrate = true;
            $this->activeTab = $resolvedTab;
        }
    }

    /**
     * Refresh the header's current academic year after the academic year modal saves.
     * Resets the manual memoization and Livewire's computed cache so the next access re-queries the database.
     */
    #[On(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT)]
    public function refreshCurrentAcademicYear(): void
    {
        $this->currentAcademicYearLoaded = false;
        $this->resolvedCurrentAcademicYear = null;
        unset($this->currentAcademicYear);
    }

    /**
     * Switch the visible academics tab, falling back to the first permitted tab for unknown, forbidden, or tampered input.
     *
     * Selecting the tab that is already open skips the re-render, so it does not reload the header's current year.
     */
    public function setTab(mixed $tab): void
    {
        $resolvedTab = $this->resolveVisibleTab($tab)->value;

        if (! $this->tabRevalidatedInHydrate && $resolvedTab === $this->activeTab) {
            $this->skipRender();

            return;
        }

        $this->tabRevalidatedInHydrate = false;
        $this->activeTab = $resolvedTab;
    }

    /**
     * Get the currently scoped school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get the current school's active academic year, if one is marked current.
     *
     * Memoized by hand because Livewire's computed cache never stores a null result. Only `id` and `name` are
     * loaded for the header, so do not call status(), isClosed(), or date helpers on the returned model.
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
     * Get the tabs the current user may open, in navigation order.
     *
     * @return list<AcademicsTab>
     */
    #[Computed]
    public function visibleTabs(): array
    {
        $user = auth()->user();

        return $user instanceof User ? AcademicsTab::visibleTo($user) : [];
    }

    /**
     * Render the academics shell page.
     */
    public function render(): View
    {
        return view('livewire.academics.index');
    }

    /**
     * Resolve requested tab input to a tab the user may open, falling back to the first permitted tab.
     */
    private function resolveVisibleTab(mixed $tab): AcademicsTab
    {
        $requestedTab = AcademicsTab::resolve($tab);
        $visibleTabs = $this->visibleTabs;

        if (in_array($requestedTab, $visibleTabs, true)) {
            return $requestedTab;
        }

        if ($visibleTabs === []) {
            abort(403);
        }

        return $visibleTabs[0];
    }
}
