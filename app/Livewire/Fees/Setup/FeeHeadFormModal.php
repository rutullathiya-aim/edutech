<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\SaveFeeHead;
use App\Livewire\Forms\FeeHeadForm;
use App\Models\FeeHead;
use App\Models\User;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Create and edit modal for fee heads, embedded by the Fee heads tab.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal.
 * The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads its data on FEE_HEADS_CHANGED_EVENT.
 */
class FeeHeadFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a fee head.
     */
    public const string OPEN_CREATE_EVENT = 'open-fee-head-create';

    /**
     * Browser event that opens the modal to edit a fee head, with a `headId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-fee-head-edit';

    /**
     * Browser event dispatched when fee head data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string FEE_HEADS_CHANGED_EVENT = 'fee-heads-changed';

    /** Server-locked ULID of the fee head being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public FeeHeadForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize fee head management on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeHead::class);
    }

    /**
     * Clear the form when the modal closes or a tampered client opens it.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add a fee head, placed after the current last head.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(): void
    {
        $this->resetForm();
        $this->form->sort_order = ((int) FeeHead::query()->max('sort_order')) + 1;
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a fee head of the current school.
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $headId): void
    {
        $head = $this->findHeadOrFail($headId);
        $this->authorize('update', $head);

        $this->resetForm();
        $this->editingId = $head->id;
        $this->editingVersion = $head->versionToken();
        $this->form->fillFromFeeHead($head);
        $this->showFormModal = true;
    }

    /**
     * Create or update the fee head through the action layer.
     */
    public function save(SaveFeeHead $saveFeeHead): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $isEditing = $this->editingId !== null;

        try {
            $existing = $isEditing ? $this->findHeadOrFail($this->editingId) : null;
            $arguments = $this->form->actionArguments();

            $saveFeeHead->handle(
                actor: $actor,
                name: $arguments['name'],
                code: $arguments['code'],
                appliesTo: $arguments['appliesTo'],
                isOptional: $arguments['isOptional'],
                sortOrder: $arguments['sortOrder'],
                isActive: $arguments['isActive'],
                existing: $existing,
                expectedVersion: $this->editingVersion,
                category: $arguments['category'],
                isRefundable: $arguments['isRefundable'],
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change fee heads.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This fee head no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            // A record-level error means the head changed elsewhere, so the tab re-reads it too.
            if (array_key_exists('fee_head', $exception->errors())) {
                $this->dispatch(self::FEE_HEADS_CHANGED_EVENT);
            }

            $this->form->applyValidationException($exception);

            return;
        }

        $this->resetForm();
        $this->dispatch(self::FEE_HEADS_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: $isEditing ? __('Fee head updated.') : __('Fee head added.'));
    }

    /**
     * Render the fee head create/edit modal.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.fee-head-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset(['editingId', 'editingVersion']);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::FEE_HEADS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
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
