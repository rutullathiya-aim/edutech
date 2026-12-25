<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\SaveConcessionType;
use App\Livewire\Forms\ConcessionTypeForm;
use App\Models\ConcessionType;
use App\Models\FeeHead;
use App\Models\User;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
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
 * Create and edit modal for concession types, embedded by the Concessions tab.
 *
 * The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads its data on CONCESSIONS_CHANGED_EVENT.
 *
 * @property-read Collection<int, FeeHead> $feeHeads
 */
class ConcessionFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a concession type.
     */
    public const string OPEN_CREATE_EVENT = 'open-concession-create';

    /**
     * Browser event that opens the modal to edit a concession type, with a `concessionTypeId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-concession-edit';

    /**
     * Browser event dispatched when concession data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string CONCESSIONS_CHANGED_EVENT = 'concessions-changed';

    /** Server-locked ULID of the concession type being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public ConcessionTypeForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize concession management on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('create', ConcessionType::class);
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
     * Open the modal to add a concession type.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(): void
    {
        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a concession type of the current school.
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $concessionTypeId): void
    {
        $concessionType = $this->findConcessionTypeOrFail($concessionTypeId);
        $this->authorize('update', $concessionType);

        $this->resetForm();
        $this->editingId = $concessionType->id;
        $this->editingVersion = $concessionType->versionToken();
        $this->form->fillFromConcessionType($concessionType);
        $this->showFormModal = true;
    }

    /**
     * Create or update the concession type through the action layer.
     */
    public function save(SaveConcessionType $saveConcessionType): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $isEditing = $this->editingId !== null;

        try {
            $existing = $isEditing ? $this->findConcessionTypeOrFail($this->editingId) : null;
            $arguments = $this->form->actionArguments();

            $saveConcessionType->handle(
                actor: $actor,
                name: $arguments['name'],
                kind: $arguments['kind'],
                value: $arguments['value'],
                feeHeadIds: $arguments['feeHeadIds'],
                isActive: $arguments['isActive'],
                existing: $existing,
                expectedVersion: $this->editingVersion,
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change concessions.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This concession no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            // A record-level error means the concession changed elsewhere, so the tab re-reads it too.
            if (array_key_exists('concession_type', $exception->errors())) {
                $this->dispatch(self::CONCESSIONS_CHANGED_EVENT);
            }

            $this->form->applyValidationException($exception);

            return;
        }

        $this->resetForm();
        $this->dispatch(self::CONCESSIONS_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: $isEditing ? __('Concession updated.') : __('Concession created.'));
    }

    /**
     * Load the school's fee heads for the covered heads checkboxes.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function feeHeads(): Collection
    {
        return FeeHead::query()
            ->select(['id', 'school_id', 'name', 'code', 'sort_order'])
            ->ordered()
            ->get();
    }

    /**
     * Render the concession create/edit modal.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.concession-form-modal');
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
        $this->dispatch(self::CONCESSIONS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a concession type of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<ConcessionType>
     */
    private function findConcessionTypeOrFail(mixed $concessionTypeId): ConcessionType
    {
        if (! is_string($concessionTypeId) || ! Str::isUlid($concessionTypeId)) {
            abort(404);
        }

        return ConcessionType::query()->findOrFail($concessionTypeId);
    }
}
