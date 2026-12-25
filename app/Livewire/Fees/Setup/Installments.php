<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\DeleteFeeInstallment;
use App\Livewire\Fees\Setup\Concerns\SelectsFeeAcademicYear;
use App\Models\AcademicYear;
use App\Models\FeeInstallment;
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
 * List and delete the fee instalments of one academic year; adding and editing happen in the embedded InstallmentFormModal.
 *
 * @property-read Collection<int, FeeInstallment> $installments
 */
class Installments extends Component
{
    use SelectsFeeAcademicYear;

    /** Server-locked ULID of the instalment targeted for deletion. */
    #[Locked]
    public ?string $deletingId = null;

    /** Server-locked instalment name shown in the delete confirmation. */
    #[Locked]
    public ?string $deletingLabel = null;

    /** Whether the delete confirmation modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showDeleteModal = false;

    /**
     * Re-authorize instalment management on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeInstallment::class);
    }

    /**
     * Select a valid academic year on initial load.
     */
    public function mount(): void
    {
        $this->normalizeAcademicYearId();
    }

    /**
     * Re-read the instalments when switching academic years.
     */
    public function updatedAcademicYearId(): void
    {
        $this->normalizeAcademicYearId();
        $this->resetValidation();
        unset($this->installments);
    }

    /**
     * Re-read the table after the instalment modal saved, or found the edited instalment changed elsewhere.
     */
    #[On(InstallmentFormModal::INSTALLMENTS_CHANGED_EVENT)]
    public function refreshInstallments(): void
    {
        $this->clearAcademicYearSelectorCaches();
        unset($this->installments);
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
     * Open the confirmation modal before deleting an unused instalment.
     */
    public function confirmDelete(mixed $installmentId): void
    {
        $installment = $this->findInstallmentOrFail($installmentId);
        $this->authorize('delete', $installment);

        $this->deletingId = $installment->id;
        $this->deletingLabel = $installment->name;
        $this->showDeleteModal = true;
    }

    /**
     * Delete the instalment targeted by the confirmation modal.
     */
    public function delete(DeleteFeeInstallment $deleteFeeInstallment): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if ($this->deletingId === null) {
            $this->resetDeleteModal();

            return;
        }

        try {
            $deleteFeeInstallment->handle($actor, $this->findInstallmentOrFail($this->deletingId));
        } catch (ModelNotFoundException) {
            $this->finishWithError(__('This instalment no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();
            $this->finishWithError(is_string($message) ? $message : __('Unable to delete instalment.'));

            return;
        }

        $this->resetDeleteModal();
        $this->refreshInstallments();
        Flux::toast(variant: 'success', text: __('Instalment deleted.'));
    }

    /**
     * Load the selected academic year's instalments with usage counts that decide whether delete is offered.
     *
     * @return Collection<int, FeeInstallment>
     */
    #[Computed]
    public function installments(): Collection
    {
        $year = $this->selectedAcademicYear;

        if (! $year instanceof AcademicYear) {
            return new Collection;
        }

        return FeeInstallment::query()
            ->where('academic_year_id', $year->id)
            ->withCount(['structureLines', 'feeCharges'])
            ->ordered()
            ->get();
    }

    /**
     * Render the instalments tab.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.installments');
    }

    /**
     * Close the delete confirmation, re-read the table, and explain why the delete did not happen.
     */
    private function finishWithError(string $message): void
    {
        $this->resetDeleteModal();
        $this->refreshInstallments();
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
     * Resolve an instalment of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<FeeInstallment>
     */
    private function findInstallmentOrFail(mixed $installmentId): FeeInstallment
    {
        if (! is_string($installmentId) || ! Str::isUlid($installmentId)) {
            abort(404);
        }

        return FeeInstallment::query()->findOrFail($installmentId);
    }
}
