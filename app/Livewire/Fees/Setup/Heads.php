<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\DeleteFeeHead;
use App\Actions\Fees\SetFeeHeadActive;
use App\Models\FeeHead;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List, activate, deactivate, and delete fee heads; adding and editing happen in the embedded FeeHeadFormModal.
 *
 * @property-read Collection<int, FeeHead> $feeHeads
 */
class Heads extends Component
{
    /** Server-locked ULID of the fee head targeted for deletion. */
    #[Locked]
    public ?string $deletingId = null;

    /** Server-locked fee head name shown in the delete confirmation. */
    #[Locked]
    public ?string $deletingLabel = null;

    /** Whether the delete confirmation modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showDeleteModal = false;

    /**
     * Re-authorize fee head management on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeHead::class);
    }

    /**
     * Re-read the table after the fee head modal saved, or found the edited head changed elsewhere.
     */
    #[On(FeeHeadFormModal::FEE_HEADS_CHANGED_EVENT)]
    public function refreshHeads(): void
    {
        unset($this->feeHeads);
    }

    /**
     * Clear delete confirmation state when the modal closes, or block a tampered client open.
     */
    public function updatedShowDeleteModal(mixed $value): void
    {
        if ($value !== true || $this->deletingId === null) {
            $this->resetDeleteModal();
        }
    }

    /**
     * Set a fee head active or inactive, as shown on the clicked button, so a stale page cannot flip it back.
     */
    public function setHeadActive(mixed $headId, mixed $active, SetFeeHeadActive $setFeeHeadActive): void
    {
        $actor = $this->actor();
        $head = $this->findHeadOrFail($headId);
        $this->authorize('update', $head);
        $targetActive = $active === true;

        if ($head->is_active !== $targetActive) {
            $setFeeHeadActive->handle($actor, $head, $targetActive);
        }

        $this->refreshHeads();
        Flux::toast(variant: 'success', text: $targetActive ? __('Fee head activated.') : __('Fee head deactivated.'));
    }

    /**
     * Open the confirmation modal before deleting an unused fee head.
     */
    public function confirmDelete(mixed $headId): void
    {
        $head = $this->findHeadOrFail($headId);
        $this->authorize('delete', $head);

        $this->deletingId = $head->id;
        $this->deletingLabel = $head->name;
        $this->showDeleteModal = true;
    }

    /**
     * Delete the fee head targeted by the confirmation modal.
     */
    public function delete(DeleteFeeHead $deleteFeeHead): void
    {
        $actor = $this->actor();

        if ($this->deletingId === null) {
            $this->resetDeleteModal();

            return;
        }

        try {
            $deleteFeeHead->handle($actor, $this->findHeadOrFail($this->deletingId));
        } catch (ModelNotFoundException) {
            $this->finishWithError(__('This fee head no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();
            $this->finishWithError(is_string($message) ? $message : __('Unable to delete fee head.'));

            return;
        }

        $this->resetDeleteModal();
        $this->refreshHeads();
        Flux::toast(variant: 'success', text: __('Fee head deleted.'));
    }

    /**
     * Load the school's fee heads with usage counts that decide between delete and deactivate.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function feeHeads(): Collection
    {
        return FeeHead::query()
            ->withCount(['structureLines', 'feeCharges', 'optionalAssignments'])
            ->ordered()
            ->get();
    }

    /**
     * Render the fee heads tab.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.heads');
    }

    /**
     * Close the delete confirmation, re-read the table, and explain why the delete did not happen.
     */
    private function finishWithError(string $message): void
    {
        $this->resetDeleteModal();
        $this->refreshHeads();
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Clear pending delete confirmation state.
     */
    private function resetDeleteModal(): void
    {
        $this->reset(['deletingId', 'deletingLabel']);
        $this->showDeleteModal = false;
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
     * Resolve a fee head of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<FeeHead>
     */
    private function findHeadOrFail(mixed $headId): FeeHead
    {
        if (! is_string($headId) || ! Str::isUlid($headId)) {
            abort(404);
        }

        return FeeHead::query()->findOrFail($headId);
    }
}
