<?php

namespace App\Livewire\Students\Fees;

use App\Actions\Fees\CancelFeeRefund;
use App\Livewire\Students\Fees\Concerns\InteractsWithStudentFeeEnrollment;
use App\Models\FeeRefund;
use App\Models\Scopes\SchoolScope;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Modal that cancels a refund voucher recorded by mistake, with an audit reason, from the student Fees tab.
 */
class CancelRefundModal extends Component
{
    use InteractsWithStudentFeeEnrollment;

    /**
     * Browser event that opens the modal, with a `refundId` parameter.
     */
    public const string OPEN_EVENT = 'open-student-refund-cancel';

    /** Server-locked ULID of the refund being cancelled. */
    #[Locked]
    public ?string $refundId = null;

    /** Server-locked voucher number shown in the modal heading. */
    #[Locked]
    public ?string $voucherNumber = null;

    /** Audit reason. Not locked because it is bound with wire:model. */
    public mixed $reason = '';

    /**
     * Re-authorize refund cancellation on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('cancel', FeeRefund::class);
    }

    /**
     * Clear the modal when it closes, or block a tampered client open that has no target refund.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->refundId === null) {
            $this->resetModal();
        }
    }

    /**
     * Open the modal for a refund of the host's student.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $refundId): void
    {
        $refund = $this->findStudentRefundOrFail($refundId);

        if ($refund->isCancelled()) {
            $this->closeAfterConflict(__('This refund was already cancelled in another session. The page has been refreshed.'));

            return;
        }

        $this->resetModal();
        $this->refundId = $refund->id;
        $this->voucherNumber = $refund->refund_number_formatted;
        $this->showModal = true;
    }

    /**
     * Cancel the refund with the entered reason.
     */
    public function confirm(CancelFeeRefund $cancelFeeRefund): void
    {
        $actor = $this->actor();

        if ($this->refundId === null) {
            $this->resetModal();

            return;
        }

        try {
            $cancelFeeRefund->handle($actor, $this->findStudentRefundOrFail($this->refundId), is_string($this->reason) ? $this->reason : '');
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to cancel refunds.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This refund no longer exists. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $conflictMessage = $errors['refund'][0] ?? null;

            if (is_string($conflictMessage)) {
                $this->closeAfterConflict($conflictMessage);

                return;
            }

            $this->applyMappedErrors($errors, [], 'reason');

            return;
        }

        $this->finishWithSuccess(__('Refund :voucher cancelled.', ['voucher' => $this->voucherNumber ?? '']));
    }

    /**
     * Render the cancel refund modal.
     */
    public function render(): View
    {
        return view('livewire.students.fees.cancel-refund-modal');
    }

    /**
     * Clear the target and inputs and close the modal.
     */
    protected function resetModal(): void
    {
        $this->reset(['enrollmentId', 'refundId', 'voucherNumber', 'reason']);
        $this->resetValidation();
        $this->showModal = false;
    }

    /**
     * Resolve a refund of the host's student in the current school.
     *
     * @throws ModelNotFoundException<FeeRefund>
     */
    private function findStudentRefundOrFail(mixed $refundId): FeeRefund
    {
        if (! is_string($refundId) || ! Str::isUlid($refundId)) {
            throw (new ModelNotFoundException)->setModel(FeeRefund::class, [$refundId]);
        }

        $schoolId = CurrentSchool::idOrFail();

        return FeeRefund::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn ($query) => $query->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('student_id', $this->studentId))
            ->findOrFail($refundId);
    }
}
