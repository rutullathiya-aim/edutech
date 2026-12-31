<?php

namespace App\Livewire\Fees\Setup;

use App\Actions\Fees\SaveFeeInstallment;
use App\Livewire\Forms\FeeInstallmentForm;
use App\Models\AcademicYear;
use App\Models\FeeInstallment;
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
 * Create and edit modal for academic-year fee instalments, embedded by the Instalments tab.
 *
 * The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads its data on INSTALLMENTS_CHANGED_EVENT.
 */
class InstallmentFormModal extends Component
{
    /**
     * Browser event that opens the modal to add an instalment, with an `academicYearId` parameter.
     */
    public const string OPEN_CREATE_EVENT = 'open-fee-installment-create';

    /**
     * Browser event that opens the modal to edit an instalment, with an `installmentId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-fee-installment-edit';

    /**
     * Browser event dispatched when instalment data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string INSTALLMENTS_CHANGED_EVENT = 'fee-installments-changed';

    /**
     * Message shown when the academic year is closed.
     */
    private const string CLOSED_YEAR_MESSAGE = 'Cannot modify instalments in a closed academic year.';

    /** Server-locked ULID of the instalment being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Server-locked ULID of the academic year the instalment belongs to. */
    #[Locked]
    public ?string $academicYearId = null;

    /** Server-locked academic year name shown in the modal subheading. */
    #[Locked]
    public ?string $academicYearName = null;

    /** Server-locked first date (YYYY-MM-DD) the due date picker allows. */
    #[Locked]
    public ?string $academicYearStartsOn = null;

    /** Server-locked last date (YYYY-MM-DD) the due date picker allows. */
    #[Locked]
    public ?string $academicYearEndsOn = null;

    /** Server-locked flag: charges already exist, so due date and sort order cannot change. */
    #[Locked]
    public bool $scheduleLocked = false;

    public FeeInstallmentForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize instalment management on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeInstallment::class);
    }

    /**
     * Clear the form when the modal closes, or block a tampered client open that has no target year.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || $this->academicYearId === null) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add an instalment to an open academic year of the current school.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(mixed $academicYearId): void
    {
        $academicYear = $this->findAcademicYearOrFail($academicYearId);

        if ($academicYear->isClosed()) {
            $this->closeAfterConflict(__(self::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();
        $this->useAcademicYear($academicYear);
        $this->form->due_date = $academicYear->starts_on->toDateString();
        $this->form->sort_order = ((int) FeeInstallment::query()->where('academic_year_id', $academicYear->id)->max('sort_order')) + 1;
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an instalment of the current school.
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $installmentId): void
    {
        $installment = $this->findInstallmentOrFail($installmentId);
        $this->authorize('update', $installment);

        if ($installment->academicYear->isClosed()) {
            $this->closeAfterConflict(__(self::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();
        $this->useAcademicYear($installment->academicYear);
        $this->editingId = $installment->id;
        $this->editingVersion = $installment->versionToken();
        $this->scheduleLocked = $installment->feeCharges()->exists();
        $this->form->fillFromInstallment($installment);
        $this->showFormModal = true;
    }

    /**
     * Create or update the instalment through the action layer.
     */
    public function save(SaveFeeInstallment $saveFeeInstallment): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if ($this->academicYearId === null) {
            $this->resetForm();

            return;
        }

        $isEditing = $this->editingId !== null;

        try {
            $academicYear = $this->findAcademicYearOrFail($this->academicYearId);
            $existing = $isEditing ? $this->findInstallmentOrFail($this->editingId) : null;
            $arguments = $this->form->actionArguments();

            $saveFeeInstallment->handle(
                actor: $actor,
                academicYear: $academicYear,
                name: $arguments['name'],
                dueDate: $arguments['dueDate'],
                graceDays: $arguments['graceDays'],
                lateFeePaise: $arguments['lateFeePaise'],
                sortOrder: $arguments['sortOrder'],
                existing: $existing,
                expectedVersion: $this->editingVersion,
                lateFeeMode: $arguments['lateFeeMode'],
                lateFeeCapPaise: $arguments['lateFeeCapPaise'],
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change instalments.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This instalment no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (array_key_exists('academic_year_id', $errors)) {
                $this->closeAfterConflict(__(self::CLOSED_YEAR_MESSAGE));

                return;
            }

            // A record-level error means the instalment changed elsewhere, so the tab re-reads it too.
            if (array_key_exists('fee_installment', $errors)) {
                $this->dispatch(self::INSTALLMENTS_CHANGED_EVENT);
            }

            $this->form->applyValidationException($exception);

            return;
        }

        $this->resetForm();
        $this->dispatch(self::INSTALLMENTS_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: $isEditing ? __('Instalment updated.') : __('Instalment added.'));
    }

    /**
     * Render the instalment create/edit modal.
     */
    public function render(): View
    {
        return view('livewire.fees.setup.installment-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset([
            'editingId',
            'editingVersion',
            'academicYearId',
            'academicYearName',
            'academicYearStartsOn',
            'academicYearEndsOn',
            'scheduleLocked',
        ]);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;
    }

    /**
     * Lock the academic year the modal adds to or edits within.
     */
    private function useAcademicYear(AcademicYear $academicYear): void
    {
        $this->academicYearId = $academicYear->id;
        $this->academicYearName = $academicYear->name;
        $this->academicYearStartsOn = $academicYear->starts_on->toDateString();
        $this->academicYearEndsOn = $academicYear->ends_on->toDateString();
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::INSTALLMENTS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve an academic year of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    private function findAcademicYearOrFail(mixed $academicYearId): AcademicYear
    {
        if (! is_string($academicYearId) || ! Str::isUlid($academicYearId)) {
            abort(404);
        }

        return AcademicYear::query()->findOrFail($academicYearId);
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

        return FeeInstallment::query()->with('academicYear')->findOrFail($installmentId);
    }
}
