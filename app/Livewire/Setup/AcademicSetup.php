<?php

namespace App\Livewire\Setup;

use App\Enums\AcademicSetupTab;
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
 * Tabbed shell for school-level academic setup modules.
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read list<AcademicSetupTab> $visibleTabs
 */
#[Title('Academics')]
class AcademicSetup extends Component
{
    /**
     * Active tab slug kept in sync with the URL query string.
     *
     * Requires `history: false` while `#[Locked]` is present: `#[Url]` applies `?tab=` server-side during mount(),
     * whereas `history: true` pushes history entries that replay client updates against the locked property on Back/Forward.
     */
    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = AcademicSetupTab::AcademicYears->value;

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Re-verify on initial mount and every subsequent Livewire hydration request that the user may open at least one tab.
     */
    public function boot(): void
    {
        $this->authorize(AcademicSetupTab::ABILITY);
    }

    /**
     * Normalize the initial tab query parameter against the tabs this user may open.
     */
    public function mount(): void
    {
        $this->activeTab = $this->resolveVisibleTab($this->activeTab)->value;
    }

    /**
     * Refresh the header's current academic year after a child tab modifies academic years.
     * Resets the manual memoization and Livewire's computed cache so the next access re-queries the database.
     */
    #[On(AcademicYears::ACADEMIC_YEAR_UPDATED_EVENT)]
    public function refreshCurrentAcademicYear(): void
    {
        $this->currentAcademicYearLoaded = false;
        $this->resolvedCurrentAcademicYear = null;
        unset($this->currentAcademicYear);
    }

    /**
     * Switch the visible academic setup tab, falling back to the first permitted tab for unknown, forbidden, or tampered input.
     *
     * Selecting the tab that is already open skips the re-render, so it does not reload the header's current year.
     */
    public function setTab(mixed $tab): void
    {
        $resolvedTab = $this->resolveVisibleTab($tab)->value;

        if ($resolvedTab === $this->activeTab) {
            $this->skipRender();

            return;
        }

        $previousTab = $this->activeTab;
        $this->activeTab = $resolvedTab;

        // Notify child components (e.g., Subjects) of tab change for conditional loading
        $this->dispatch('academic-tab-changed', tab: $resolvedTab, previousTab: $previousTab);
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
     * Get the setup tabs the current user may open, in navigation order.
     *
     * @return list<AcademicSetupTab>
     */
    #[Computed]
    public function visibleTabs(): array
    {
        $user = auth()->user();

        return $user instanceof User ? AcademicSetupTab::visibleTo($user) : [];
    }

    /**
     * Render the academic setup shell page.
     */
    public function render(): View
    {
        return view('livewire.setup.academic-setup');
    }

    /**
     * Resolve requested tab input to a tab the user may open, falling back to the first permitted tab.
     */
    private function resolveVisibleTab(mixed $tab): AcademicSetupTab
    {
        $requestedTab = AcademicSetupTab::resolve($tab);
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
