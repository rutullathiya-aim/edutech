<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\UpdateReceiptPrefix;
use App\Models\FeeHead;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Edit the school's receipt numbering prefix.
 */
class Receipts extends Component
{
    /** Prefix shown before the academic year and serial on new receipts. Not locked because it is bound with wire:model. */
    public mixed $receipt_prefix = '';

    /**
     * Re-authorize fee settings access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeHead::class);
    }

    /**
     * Load the school's current receipt prefix.
     */
    public function mount(): void
    {
        $this->receipt_prefix = CurrentSchool::getOrFail()->receiptPrefix();
    }

    /**
     * Save the receipt numbering prefix used by future receipts.
     */
    public function save(UpdateReceiptPrefix $updateReceiptPrefix): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $updated = $updateReceiptPrefix->handle($actor, is_string($this->receipt_prefix) ? $this->receipt_prefix : '');
        $this->receipt_prefix = $updated->receiptPrefix();

        Flux::toast(
            variant: 'success',
            text: __('Receipt numbering prefix saved (:prefix). New receipts will use this prefix.', ['prefix' => $this->receipt_prefix]),
        );
    }

    /**
     * Render the receipt settings tab.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.receipts');
    }
}
