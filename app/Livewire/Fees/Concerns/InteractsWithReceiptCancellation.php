<?php

namespace App\Livewire\Fees\Concerns;

use App\Actions\Fees\CancelFeeReceipt;
use App\Actions\Fees\Data\CancelFeeReceiptResult;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\User;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;

/**
 * Shared receipt cancellation modal state and bounce-charge handling for Fee screens.
 */
trait InteractsWithReceiptCancellation
{
    public bool $showCancelReceiptModal = false;

    public string $cancellingReceiptId = '';

    public string $cancelReceiptReason = '';

    public bool $cancelReceiptAddBounce = false;

    public string $cancelReceiptBounceHeadId = '';

    public string $cancelReceiptBounceAmountInput = '';

    /**
     * Load active fee heads for bounce and manual charge selectors.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function activeFeeHeads(): Collection
    {
        if (! (auth()->user()?->can('create', FeeCharge::class) ?? false)) {
            return new Collection;
        }

        return FeeHead::query()
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Determine whether the signed-in user may also record a bounce fee when cancelling a receipt.
     */
    #[Computed]
    public function canAddBounceChargeOnCancel(): bool
    {
        return auth()->user()?->can('create', FeeCharge::class) ?? false;
    }

    /**
     * Open the cancel receipt modal for a given receipt ID.
     */
    public function openCancelReceiptModal(string $receiptId): void
    {
        $receipt = FeeReceipt::query()->findOrFail($receiptId);
        $this->authorize('cancel', $receipt);

        $firstFeeHead = $this->activeFeeHeads->first();
        $this->cancellingReceiptId = $receipt->id;
        $this->cancelReceiptReason = '';
        $this->cancelReceiptAddBounce = false;
        $this->cancelReceiptBounceHeadId = $firstFeeHead instanceof FeeHead ? $firstFeeHead->id : '';
        $this->cancelReceiptBounceAmountInput = '';
        $this->resetValidation();
        $this->showCancelReceiptModal = true;
    }

    /**
     * Confirm receipt cancellation, reversing paid_paise and optionally creating a bounce fee.
     */
    public function confirmCancelReceipt(CancelFeeReceipt $cancelFeeReceipt): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $receipt = FeeReceipt::query()->findOrFail($this->cancellingReceiptId);
        $this->authorize('cancel', $receipt);

        $addBounce = $this->cancelReceiptAddBounce && $this->canAddBounceChargeOnCancel;
        $bounceHead = null;
        $bouncePaise = null;

        if ($addBounce) {
            $trimmedBounceAmount = trim($this->cancelReceiptBounceAmountInput);

            if ($trimmedBounceAmount === '') {
                throw ValidationException::withMessages([
                    'cancelReceiptBounceAmountInput' => __('Please enter a bounce charge amount.'),
                ]);
            }

            try {
                $bouncePaise = Money::toPaise($trimmedBounceAmount);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'cancelReceiptBounceAmountInput' => $exception->getMessage(),
                ]);
            }

            $bounceHead = FeeHead::query()->find($this->cancelReceiptBounceHeadId);

            if (! $bounceHead instanceof FeeHead) {
                throw ValidationException::withMessages([
                    'cancelReceiptBounceHeadId' => __('Select a fee head for the bounce charge.'),
                ]);
            }
        }

        try {
            $result = $cancelFeeReceipt->handle(
                actor: $actor,
                receipt: $receipt,
                reason: $this->cancelReceiptReason,
                addBounceCharge: $addBounce,
                bounceFeeHead: $bounceHead,
                bounceAmountPaise: $bouncePaise,
            );
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'reason', 'receipt', 'academic_year_id' => 'cancelReceiptReason',
                    'bounce_fee_head_id', 'fee_head' => 'cancelReceiptBounceHeadId',
                    'bounce_amount_paise' => 'cancelReceiptBounceAmountInput',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->reset([
            'showCancelReceiptModal',
            'cancellingReceiptId',
            'cancelReceiptReason',
            'cancelReceiptAddBounce',
            'cancelReceiptBounceHeadId',
            'cancelReceiptBounceAmountInput',
        ]);

        $this->afterReceiptCancelled($result);

        Flux::toast(
            variant: 'success',
            text: $result->bounceCharge !== null
                ? __('Receipt :number cancelled and bounce charge added.', ['number' => $result->receipt->receipt_number_formatted])
                : __('Receipt :number cancelled.', ['number' => $result->receipt->receipt_number_formatted]),
        );
    }

    /**
     * Refresh component computed properties after cancelling a receipt.
     */
    abstract protected function afterReceiptCancelled(CancelFeeReceiptResult $result): void;
}
