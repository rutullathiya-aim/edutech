<?php

namespace App\Livewire\Students\Fees;

use App\Actions\Fees\CancelFeeCharge;
use App\Livewire\Students\Fees\Concerns\InteractsWithStudentFeeEnrollment;
use App\Models\FeeCharge;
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
 * Modal that cancels an unpaid fee charge with an audit reason from the student Fees tab.
 */
class CancelChargeModal extends Component
{
    use InteractsWithStudentFeeEnrollment;

    /**
     * Browser event that opens the modal, with a `chargeId` parameter.
     */
    public const string OPEN_EVENT = 'open-student-charge-cancel';

    /** Server-locked ULID of the charge being cancelled. */
    #[Locked]
    public ?string $chargeId = null;

    /** Server-locked charge label shown in the modal heading. */
    #[Locked]
    public ?string $chargeLabel = null;

    /** Audit reason. Not locked because it is bound with wire:model. */
    public mixed $reason = '';

    /**
     * Re-authorize charge management on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeCharge::class);
    }

    /**
     * Clear the modal when it closes, or block a tampered client open that has no target charge.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->chargeId === null) {
            $this->resetModal();
        }
    }

    /**
     * Open the modal for a charge of the host's student.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $chargeId): void
    {
        $charge = $this->findStudentChargeOrFail($chargeId);
        $this->authorize('delete', $charge);

        if ($charge->isCancelled() || $charge->paid_paise > 0) {
            $this->closeAfterConflict(__('This charge was paid or cancelled in another session. The page has been refreshed.'));

            return;
        }

        $this->resetModal();
        $this->chargeId = $charge->id;
        $this->chargeLabel = $charge->feeHead->name;
        $this->showModal = true;
    }

    /**
     * Cancel the charge with the entered reason.
     */
    public function confirm(CancelFeeCharge $cancelFeeCharge): void
    {
        $actor = $this->actor();

        if ($this->chargeId === null) {
            $this->resetModal();

            return;
        }

        try {
            $charge = $this->findStudentChargeOrFail($this->chargeId);
            $this->authorize('delete', $charge);
            $cancelFeeCharge->handle($actor, $charge, is_string($this->reason) ? $this->reason : '');
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to cancel this charge.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This charge no longer exists. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $conflictMessage = $errors['fee_charge'][0] ?? $errors['academic_year_id'][0] ?? null;

            if (is_string($conflictMessage)) {
                $this->closeAfterConflict($conflictMessage);

                return;
            }

            $this->applyMappedErrors($errors, [], 'reason');

            return;
        }

        $this->finishWithSuccess(__('Fee charge cancelled.'));
    }

    /**
     * Render the cancel charge modal.
     */
    public function render(): View
    {
        return view('livewire.students.fees.cancel-charge-modal');
    }

    /**
     * Clear the target and inputs and close the modal.
     */
    protected function resetModal(): void
    {
        $this->reset(['enrollmentId', 'chargeId', 'chargeLabel', 'reason']);
        $this->resetValidation();
        $this->showModal = false;
    }

    /**
     * Resolve a fee charge of the host's student in the current school.
     *
     * @throws ModelNotFoundException<FeeCharge>
     */
    private function findStudentChargeOrFail(mixed $chargeId): FeeCharge
    {
        if (! is_string($chargeId) || ! Str::isUlid($chargeId)) {
            throw (new ModelNotFoundException)->setModel(FeeCharge::class, [$chargeId]);
        }

        $schoolId = CurrentSchool::idOrFail();

        return FeeCharge::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('enrollment', fn ($query) => $query->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('student_id', $this->studentId))
            ->with('feeHead:id,school_id,name')
            ->findOrFail($chargeId);
    }
}
