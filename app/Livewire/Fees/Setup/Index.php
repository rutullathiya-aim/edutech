<?php

namespace App\Livewire\Fees\Setup;

use App\Enums\FeeSetupTab;
use App\Models\FeeHead;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tabbed shell for fee setup: fee structure, fee heads, instalments, concessions, and receipt numbering.
 */
#[Title('Fee setup')]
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
    public string $activeTab = FeeSetupTab::Structure->value;

    /**
     * Re-authorize fee setup access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeHead::class);
    }

    /**
     * Normalize the initial tab query parameter.
     */
    public function mount(): void
    {
        $this->activeTab = FeeSetupTab::resolve($this->activeTab)->value;
    }

    /**
     * Switch the visible tab, falling back to the default tab for unknown or tampered input.
     *
     * Selecting the tab that is already open skips the re-render.
     */
    public function setTab(mixed $tab): void
    {
        $resolvedTab = FeeSetupTab::resolve($tab)->value;

        if ($resolvedTab === $this->activeTab) {
            $this->skipRender();

            return;
        }

        $this->activeTab = $resolvedTab;
    }

    /**
     * Render the fee setup shell page.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.index');
    }
}
