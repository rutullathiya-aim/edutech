<?php

namespace App\Livewire\Fees;

use App\Actions\Fees\CancelFeeReceipt;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeReceipt;
use App\Models\User;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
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
 * Receipt cancellation modal, with an optional cheque bounce charge, embedded by the Collect screen and the student Fees tab.
 *
 * Hosts open it with OPEN_EVENT and re-read balances on RECEIPT_CANCELLED_EVENT, which is also sent when a
 * cancellation finds the receipt already changed elsewhere.
 *
 * @property-read bool $canAddBounceCharge
 * @property-read Collection<int, FeeHead> $activeFeeHeads
 */
class CancelReceiptModal extends Component
{
    /**
     * Browser event that opens the modal, with a `receiptId` parameter.
     */
    public const string OPEN_EVENT = 'open-receipt-cancel';

    /**
     * Browser event dispatched when a receipt was cancelled, or found already cancelled, so the host re-reads it.
     */
    public const string RECEIPT_CANCELLED_EVENT = 'fee-receipt-cancelled';

    /** Server-locked student ULID that limits which receipts this host may cancel, or null for any receipt in the school. */
    #[Locked]
    public ?string $studentId = null;

    /** Server-locked ULID of the receipt being cancelled. */
    #[Locked]
    public ?string $receiptId = null;

    /** Server-locked receipt number shown in the modal heading. */
    #[Locked]
    public ?string $receiptNumber = null;

    /** Audit reason for the cancellation. Not locked because it is bound with wire:model. */
    public mixed $reason = '';

    /** Whether to add a bounce charge too. Not locked because it is bound with wire:model.live. */
    public mixed $addBounceCharge = false;

    /** Fee head for the bounce charge. Not locked because it is bound with wire:model. */
    public mixed $bounceFeeHeadId = '';

    /** Bounce charge amount in rupees. Not locked because it is bound with wire:model. */
    public mixed $bounceAmount = '';

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showModal = false;

    /**
     * Re-authorize receipt cancellation on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('cancel', FeeReceipt::class);
    }

    /**
     * Limit the modal to one student's receipts when the host shows a single student.
     */
    public function mount(?string $studentId = null): void
    {
        $this->studentId = $studentId;
    }

    /**
     * Clear the modal when it closes, or block a tampered client open that has no target receipt.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->receiptId === null) {
            $this->resetModal();
        }
    }

    /**
     * Open the modal for a receipt this host may cancel.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $receiptId): void
    {
        $receipt = $this->findReceiptOrFail($receiptId);
        $this->authorize('cancel', $receipt);

        if ($receipt->isCancelled()) {
            $this->closeAfterConflict(__('This receipt has already been cancelled.'));

            return;
        }

        $this->resetModal();
        $firstFeeHead = $this->activeFeeHeads->first();
        $this->receiptId = $receipt->id;
        $this->receiptNumber = $receipt->receipt_number_formatted;
        $this->bounceFeeHeadId = $firstFeeHead instanceof FeeHead ? $firstFeeHead->id : '';
        $this->showModal = true;
    }

    /**
     * Cancel the receipt, reversing its payments, and optionally add a bounce charge.
     */
    public function confirm(CancelFeeReceipt $cancelFeeReceipt): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if ($this->receiptId === null) {
            $this->resetModal();

            return;
        }

        $addBounceCharge = $this->addBounceCharge === true && $this->canAddBounceCharge;

        try {
            $receipt = $this->findReceiptOrFail($this->receiptId);
            [$bounceFeeHead, $bouncePaise] = $addBounceCharge ? $this->bounceChargeInput() : [null, null];

            $result = $cancelFeeReceipt->handle(
                actor: $actor,
                receipt: $receipt,
                reason: is_string($this->reason) ? $this->reason : '',
                addBounceCharge: $addBounceCharge,
                bounceFeeHead: $bounceFeeHead,
                bounceAmountPaise: $bouncePaise,
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to cancel this receipt.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This receipt no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $conflictMessage = $errors['receipt'][0] ?? $errors['academic_year_id'][0] ?? null;

            if (is_string($conflictMessage)) {
                $this->closeAfterConflict($conflictMessage);

                return;
            }

            $this->applyValidationErrors($errors);

            return;
        }

        $this->resetModal();
        $this->dispatch(self::RECEIPT_CANCELLED_EVENT);

        Flux::toast(
            variant: 'success',
            text: $result->bounceCharge !== null
                ? __('Receipt :number cancelled and bounce charge added.', ['number' => $result->receipt->receipt_number_formatted])
                : __('Receipt :number cancelled.', ['number' => $result->receipt->receipt_number_formatted]),
        );
    }

    /**
     * Determine whether the signed-in user may also record a bounce charge.
     */
    #[Computed]
    public function canAddBounceCharge(): bool
    {
        return auth()->user()?->can('create', FeeCharge::class) ?? false;
    }

    /**
     * Load active fee heads for the bounce charge picker.
     *
     * @return Collection<int, FeeHead>
     */
    #[Computed]
    public function activeFeeHeads(): Collection
    {
        if (! $this->canAddBounceCharge) {
            return new Collection;
        }

        return FeeHead::query()
            ->select(['id', 'school_id', 'name', 'code', 'sort_order'])
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Render the receipt cancellation modal.
     */
    public function render(): View
    {
        return view('livewire.fees.cancel-receipt-modal');
    }

    /**
     * Read the bounce charge head and amount, reporting bad input under the matching fields.
     *
     * @return array{0: FeeHead, 1: int}
     *
     * @throws ValidationException
     */
    private function bounceChargeInput(): array
    {
        $trimmedAmount = is_string($this->bounceAmount) ? trim($this->bounceAmount) : '';

        if ($trimmedAmount === '') {
            throw ValidationException::withMessages([
                'bounce_amount_paise' => __('Please enter a bounce charge amount.'),
            ]);
        }

        try {
            $bouncePaise = Money::toPaise($trimmedAmount);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'bounce_amount_paise' => $exception->getMessage(),
            ]);
        }

        $bounceFeeHead = is_string($this->bounceFeeHeadId) && $this->bounceFeeHeadId !== ''
            ? $this->activeFeeHeads->firstWhere('id', $this->bounceFeeHeadId)
            : null;

        if (! $bounceFeeHead instanceof FeeHead) {
            throw ValidationException::withMessages([
                'bounce_fee_head_id' => __('Select a fee head for the bounce charge.'),
            ]);
        }

        return [$bounceFeeHead, $bouncePaise];
    }

    /**
     * Show action validation errors beside the modal fields.
     *
     * @param  array<string, array<int, string>>  $errors
     */
    private function applyValidationErrors(array $errors): void
    {
        $this->resetValidation();

        foreach ($errors as $key => $messages) {
            $field = match ($key) {
                'bounce_fee_head_id', 'fee_head' => 'bounceFeeHeadId',
                'bounce_amount_paise' => 'bounceAmount',
                default => 'reason',
            };

            foreach ($messages as $message) {
                $this->addError($field, $message);
            }
        }
    }

    /**
     * Clear the target and inputs and close the modal.
     */
    private function resetModal(): void
    {
        $this->reset(['receiptId', 'receiptNumber', 'reason', 'addBounceCharge', 'bounceFeeHeadId', 'bounceAmount']);
        $this->resetValidation();
        $this->showModal = false;
    }

    /**
     * Close the modal, refresh the host, and explain why the cancellation could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetModal();
        $this->dispatch(self::RECEIPT_CANCELLED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a receipt of the current school, and of the host's student when set, or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<FeeReceipt>
     */
    private function findReceiptOrFail(mixed $receiptId): FeeReceipt
    {
        if (! is_string($receiptId) || ! Str::isUlid($receiptId)) {
            throw (new ModelNotFoundException)->setModel(FeeReceipt::class, [$receiptId]);
        }

        return FeeReceipt::query()
            ->when($this->studentId !== null, fn (Builder $query): Builder => $query->whereHas(
                'enrollment',
                fn (Builder $enrollmentQuery): Builder => $enrollmentQuery->where('student_id', $this->studentId),
            ))
            ->findOrFail($receiptId);
    }
}
