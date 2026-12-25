<?php

namespace App\Livewire\Students\Fees;

use App\Actions\Fees\AddManualCharge;
use App\Livewire\Students\Fees\Concerns\InteractsWithStudentFeeEnrollment;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\Scopes\SchoolScope;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Modal that adds an ad-hoc charge, such as an ID card or a fine, to one enrollment from the student Fees tab.
 *
 * @property-read Collection<int, FeeHead> $activeFeeHeads
 */
class ManualChargeModal extends Component
{
    use InteractsWithStudentFeeEnrollment;

    /**
     * Browser event that opens the modal, with an `enrollmentId` parameter.
     */
    public const string OPEN_EVENT = 'open-student-manual-charge';

    /** Fee head ULID. Not locked because it is bound with wire:model. */
    public mixed $feeHeadId = '';

    /** Charge amount in rupees. Not locked because it is bound with wire:model. */
    public mixed $amount = '';

    /** Due date (Y-m-d). Not locked because it is bound with wire:model. */
    public mixed $dueDate = '';

    /** Charge description. Not locked because it is bound with wire:model. */
    public mixed $description = '';

    /**
     * Re-authorize charge management on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeCharge::class);
    }

    /**
     * Open the modal for an enrollment of the host's student, defaulting to the first fee head and today.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $enrollmentId): void
    {
        $enrollment = $this->findStudentEnrollmentOrFail($enrollmentId);

        if ($enrollment->academicYear->isClosed()) {
            $this->closeAfterConflict(__('This academic year is closed. Charges can no longer be added.'));

            return;
        }

        $this->resetModal();
        $firstFeeHead = $this->activeFeeHeads->first();
        $this->enrollmentId = $enrollment->id;
        $this->feeHeadId = $firstFeeHead instanceof FeeHead ? $firstFeeHead->id : '';
        $this->dueDate = CurrentSchool::getOrFail()->today()->toDateString();
        $this->showModal = true;
    }

    /**
     * Add the manual charge to the enrollment.
     */
    public function save(AddManualCharge $addManualCharge): void
    {
        $actor = $this->actor();

        if ($this->enrollmentId === null) {
            $this->resetModal();

            return;
        }

        $this->resetValidation();
        $trimmedAmount = is_string($this->amount) ? trim($this->amount) : '';

        if ($trimmedAmount === '') {
            $this->addError('amount', __('Please enter a charge amount.'));

            return;
        }

        try {
            $amountPaise = Money::toPaise($trimmedAmount);
        } catch (InvalidArgumentException $exception) {
            $this->addError('amount', $exception->getMessage());

            return;
        }

        $feeHead = $this->activeFeeHeads->firstWhere('id', is_string($this->feeHeadId) ? $this->feeHeadId : null);

        if (! $feeHead instanceof FeeHead) {
            $this->addError('feeHeadId', __('Select a fee head.'));

            return;
        }

        try {
            $addManualCharge->handle(
                actor: $actor,
                enrollment: $this->findStudentEnrollmentOrFail($this->enrollmentId),
                feeHead: $feeHead,
                amountPaise: $amountPaise,
                dueDate: is_string($this->dueDate) ? $this->dueDate : '',
                description: is_string($this->description) ? $this->description : '',
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add charges for this student.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This enrollment no longer exists. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $yearMessage = $exception->errors()['academic_year_id'][0] ?? null;

            if (is_string($yearMessage)) {
                $this->closeAfterConflict($yearMessage);

                return;
            }

            unset($this->activeFeeHeads);
            $this->applyMappedErrors($exception->errors(), [
                'amount_paise' => 'amount',
                'due_date' => 'dueDate',
                'fee_head_id' => 'feeHeadId',
                'fee_head' => 'feeHeadId',
            ], 'description');

            return;
        }

        $this->finishWithSuccess(__('Manual fee charge added.'));
    }

    /**
     * Load active fee heads for the picker.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function activeFeeHeads(): Collection
    {
        return FeeHead::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->active()
            ->ordered()
            ->get(['id', 'school_id', 'name', 'code', 'sort_order']);
    }

    /**
     * Render the manual charge modal.
     */
    public function render(): View
    {
        return view('livewire.students.fees.manual-charge-modal');
    }

    /**
     * Clear the target and inputs and close the modal.
     */
    protected function resetModal(): void
    {
        $this->reset(['enrollmentId', 'feeHeadId', 'amount', 'dueDate', 'description']);
        $this->resetValidation();
        $this->showModal = false;
    }
}
