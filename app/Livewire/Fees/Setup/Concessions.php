<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\SetConcessionTypeActive;
use App\Models\ConcessionType;
use App\Models\FeeHead;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List, activate, and deactivate concession types; adding and editing happen in the embedded ConcessionFormModal.
 *
 * @property-read Collection<int, ConcessionType> $concessionTypes
 * @property-read SupportCollection<string, string> $feeHeadNames
 */
class Concessions extends Component
{
    /**
     * Re-authorize concession management on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', ConcessionType::class);
    }

    /**
     * Re-read the table after the concession modal saved, or found the edited concession changed elsewhere.
     */
    #[On(ConcessionFormModal::CONCESSIONS_CHANGED_EVENT)]
    public function refreshConcessions(): void
    {
        unset($this->concessionTypes, $this->feeHeadNames);
    }

    /**
     * Set a concession active or inactive, as shown on the clicked button, so a stale page cannot flip it back.
     */
    public function setConcessionActive(mixed $concessionTypeId, mixed $active, SetConcessionTypeActive $setConcessionTypeActive): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (! is_string($concessionTypeId) || ! Str::isUlid($concessionTypeId)) {
            abort(404);
        }

        $concessionType = ConcessionType::query()->findOrFail($concessionTypeId);
        $this->authorize('update', $concessionType);
        $targetActive = $active === true;

        if ($concessionType->is_active !== $targetActive) {
            $setConcessionTypeActive->handle($actor, $concessionType, $targetActive);
        }

        $this->refreshConcessions();
        Flux::toast(variant: 'success', text: $targetActive ? __('Concession activated.') : __('Concession deactivated.'));
    }

    /**
     * Load the school's concession types by name.
     *
     * @return Collection<int, ConcessionType>
     */
    #[Computed]
    public function concessionTypes(): Collection
    {
        return ConcessionType::query()->orderBy('name')->get();
    }

    /**
     * Map fee head ULIDs to names for the covered heads column.
     *
     * @return SupportCollection<string, string>
     */
    #[Computed]
    public function feeHeadNames(): SupportCollection
    {
        /** @var SupportCollection<string, string> $names */
        $names = FeeHead::query()->pluck('name', 'id');

        return $names;
    }

    /**
     * Render the concessions tab.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.concessions');
    }
}
