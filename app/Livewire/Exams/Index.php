<?php

namespace App\Livewire\Exams;

use App\Enums\ExamsTab;
use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tabbed shell for the Exams module: exam setup, the signed-in teacher's marks entry, and grade scales.
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read list<ExamsTab> $visibleTabs
 */
#[Title('Exams')]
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
    public string $activeTab = ExamsTab::Exams->value;

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Track whether hydrate() rewrote a revoked tab so setTab() still renders the fallback tab.
     */
    private bool $tabRevalidatedInHydrate = false;

    /**
     * Enforce Exams access on every Livewire lifecycle request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Exam::class);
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
     * Switch the visible tab, falling back to the first permitted tab for unknown, forbidden, or tampered input.
     *
     * Selecting the tab that is already open skips the re-render.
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
     * Get the current school's active academic year for the header, if one is marked current.
     *
     * Memoized by hand because Livewire's computed cache never stores a null result. Only `id` and `name` are loaded.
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
     * @return list<ExamsTab>
     */
    #[Computed]
    public function visibleTabs(): array
    {
        $user = auth()->user();

        return $user instanceof User ? ExamsTab::visibleTo($user) : [];
    }

    /**
     * Render the Exams shell page.
     */
    public function render(): View
    {
        return view('livewire.exams.index');
    }

    /**
     * Resolve requested tab input to a tab the user may open, falling back to the first permitted tab.
     */
    private function resolveVisibleTab(mixed $tab): ExamsTab
    {
        $requestedTab = ExamsTab::resolve($tab);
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
