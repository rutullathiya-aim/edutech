<?php

namespace App\Livewire\Students\Fees;

use App\Actions\Fees\RecordFeeRefund;
use App\Enums\PaymentMode;
use App\Livewire\Students\Fees\Concerns\InteractsWithStudentFeeEnrollment;
use App\Models\FeeCharge;
use App\Models\FeeRefund;
use App\Models\Scopes\SchoolScope;
use App\Support\Money;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Modal that pays money back against one enrollment's paid charges, such as a caution deposit when the student leaves.
 *
 * @property-read Collection<int, FeeCharge> $refundableCharges
 * @property-read PaymentMode $selectedPaymentMode
 */
class RefundModal extends Component
{
    use InteractsWithStudentFeeEnrollment;

    /**
     * Browser event that opens the modal, with an `enrollmentId` parameter.
     */
    public const string OPEN_EVENT = 'open-student-refund';

    /** Server-locked key that makes a double-submitted refund record once. */
    #[Locked]
    public string $idempotencyKey = '';

    /** Rupee amounts to refund keyed by fee charge ULID. Not locked because the cells are bound with wire:model. */
    public mixed $amounts = [];

    /** Refund date (Y-m-d). Not locked because it is bound with wire:model. */
    public mixed $refundedOn = '';

    /** Payment mode value. Not locked because it is bound with wire:model.live. */
    public mixed $paymentMode = PaymentMode::Cash->value;

    /** Cheque number, UTR, or other reference. Not locked because it is bound with wire:model. */
    public mixed $reference = '';

    /** Why the money is paid back. Not locked because it is bound with wire:model. */
    public mixed $reason = '';

    /**
     * Re-authorize refunds on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', FeeRefund::class);
    }

    /**
     * Open the modal for an enrollment of the host's student, offering its charges that still hold paid money.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $enrollmentId): void
    {
        $enrollment = $this->findStudentEnrollmentOrFail($enrollmentId);

        $this->resetModal();
        $this->enrollmentId = $enrollment->id;
        $this->idempotencyKey = strtolower((string) Str::ulid());
        $this->refundedOn = CurrentSchool::getOrFail()->today()->toDateString();

        if ($this->refundableCharges->isEmpty()) {
            $this->closeAfterConflict(__('Nothing paid on this enrollment is left to refund.'));

            return;
        }

        $this->showModal = true;
    }

    /**
     * Fill a charge's refund amount with everything still refundable on it.
     */
    public function refundInFull(mixed $chargeId): void
    {
        $charge = is_string($chargeId) ? $this->refundableCharges->firstWhere('id', $chargeId) : null;

        if ($charge instanceof FeeCharge) {
            $amounts = is_array($this->amounts) ? $this->amounts : [];
            $amounts[$charge->id] = Money::toRupeeInput($charge->refundablePaise());
            $this->amounts = $amounts;
        }
    }

    /**
     * Record the refund voucher.
     */
    public function save(RecordFeeRefund $recordFeeRefund): void
    {
        $actor = $this->actor();

        if ($this->enrollmentId === null) {
            $this->resetModal();

            return;
        }

        $this->resetValidation();
        $lines = $this->refundLines();

        if ($lines === null) {
            return;
        }

        try {
            $refund = $recordFeeRefund->handle(
                actor: $actor,
                enrollment: $this->findStudentEnrollmentOrFail($this->enrollmentId),
                lines: $lines,
                paymentMode: $this->selectedPaymentMode,
                refundedOn: is_string($this->refundedOn) ? $this->refundedOn : '',
                idempotencyKey: $this->idempotencyKey,
                reference: is_string($this->reference) ? $this->reference : null,
                reason: is_string($this->reason) ? $this->reason : '',
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to record refunds.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This enrollment no longer exists. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            unset($this->refundableCharges);
            $fieldMap = ['refunded_on' => 'refundedOn', 'reference' => 'reference', 'reason' => 'reason'];

            foreach ($exception->errors() as $key => $messages) {
                $field = str_starts_with($key, 'lines.') ? 'amounts.'.substr($key, strlen('lines.')) : ($fieldMap[$key] ?? 'amounts');

                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            return;
        }

        $this->finishWithSuccess(__('Refund :voucher recorded for :amount.', [
            'voucher' => $refund->refund_number_formatted,
            'amount' => Money::format($refund->amount_paise),
        ]));
    }

    /**
     * List the enrollment's charges that still hold paid money, refundable heads such as caution deposits first.
     *
     * @return Collection<int, FeeCharge>
     */
    #[Computed]
    public function refundableCharges(): Collection
    {
        if ($this->enrollmentId === null) {
            return new Collection;
        }

        return FeeCharge::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->where('enrollment_id', $this->enrollmentId)
            ->whereNull('cancelled_at')
            ->whereColumn('paid_paise', '>', 'refunded_paise')
            ->with(['feeHead:id,school_id,name,code,sort_order,is_refundable', 'installment:id,school_id,name'])
            ->get()
            ->sortBy(static fn (FeeCharge $charge): string => sprintf('%d-%05d-%s', $charge->feeHead->is_refundable ? 0 : 1, $charge->feeHead->sort_order, $charge->due_date->toDateString()))
            ->values();
    }

    /**
     * Resolve the chosen payment mode, falling back to cash for a tampered value.
     */
    #[Computed]
    public function selectedPaymentMode(): PaymentMode
    {
        return is_string($this->paymentMode) ? (PaymentMode::tryFrom($this->paymentMode) ?? PaymentMode::Cash) : PaymentMode::Cash;
    }

    /**
     * Render the refund modal.
     */
    public function render(): View
    {
        return view('livewire.students.fees.refund-modal');
    }

    /**
     * Clear the target and inputs and close the modal.
     */
    protected function resetModal(): void
    {
        $this->reset(['enrollmentId', 'idempotencyKey', 'amounts', 'refundedOn', 'paymentMode', 'reference', 'reason']);
        $this->resetValidation();
        unset($this->refundableCharges);
        $this->showModal = false;
    }

    /**
     * Read the entered amounts as refund lines, or add field errors and return null when one cannot be read.
     *
     * @return list<array{fee_charge_id: string, amount_paise: int}>|null
     */
    private function refundLines(): ?array
    {
        $amounts = is_array($this->amounts) ? $this->amounts : [];
        $lines = [];

        foreach ($this->refundableCharges as $charge) {
            $rawAmount = $amounts[$charge->id] ?? '';
            $amountText = is_string($rawAmount) ? trim($rawAmount) : '';

            if ($amountText === '') {
                continue;
            }

            try {
                $lines[] = ['fee_charge_id' => $charge->id, 'amount_paise' => Money::toPaise($amountText)];
            } catch (InvalidArgumentException) {
                $this->addError("amounts.{$charge->id}", __('Enter the amount in rupees, like 2500 or 2500.50.'));
            }
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return null;
        }

        return $lines;
    }
}
