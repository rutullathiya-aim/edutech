<?php

namespace App\Livewire\Forms;

use App\Concerns\NormalizesFormInput;
use App\Enums\LateFeeMode;
use App\Models\FeeInstallment;
use App\Support\Money;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

/**
 * Livewire form state and typed argument builder for creating and editing academic-year fee instalments.
 */
class FeeInstallmentForm extends Form
{
    use NormalizesFormInput;

    /** Instalment name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Due date in YYYY-MM-DD format. Not locked because it is bound with wire:model. */
    public mixed $due_date = '';

    /** Days after the due date before a late fee applies. Not locked because it is bound with wire:model. */
    public mixed $grace_days = 0;

    /** Late fee in rupees (the fixed amount, or the amount per day or per month). Not locked because it is bound with wire:model. */
    public mixed $late_fee = '0';

    /** How the late fee grows after the grace period. Not locked because it is bound with wire:model. */
    public mixed $late_fee_mode = LateFeeMode::Flat->value;

    /** Most late fee charged per instalment, in rupees; blank for no cap. Not locked because it is bound with wire:model. */
    public mixed $late_fee_cap = '';

    /** Billing order within the academic year. Not locked because it is bound with wire:model. */
    public mixed $sort_order = 1;

    /**
     * Populate the form fields from an existing instalment.
     *
     * Callers reset the form first.
     */
    public function fillFromInstallment(FeeInstallment $installment): void
    {
        $this->name = $installment->name;
        $this->due_date = $installment->due_date->toDateString();
        $this->grace_days = $installment->grace_days;
        $this->late_fee = Money::toRupeeInput($installment->late_fee_paise);
        $this->late_fee_mode = $installment->late_fee_mode->value;
        $this->late_fee_cap = $installment->late_fee_cap_paise !== null ? Money::toRupeeInput($installment->late_fee_cap_paise) : '';
        $this->sort_order = $installment->sort_order;
    }

    /**
     * Build the typed SaveFeeInstallment arguments, reporting malformed input under this form's field names.
     *
     * @return array{name: string, dueDate: string, graceDays: int, lateFeePaise: int, lateFeeMode: LateFeeMode, lateFeeCapPaise: int|null, sortOrder: int}
     *
     * @throws ValidationException
     */
    public function actionArguments(): array
    {
        $lateFeeMode = is_string($this->late_fee_mode) ? LateFeeMode::tryFrom($this->late_fee_mode) : null;

        if (! $lateFeeMode instanceof LateFeeMode) {
            throw ValidationException::withMessages([
                'late_fee_mode' => __('Choose how the late fee is charged.'),
            ]);
        }

        $lateFeeCapPaise = is_string($this->late_fee_cap) && trim($this->late_fee_cap) !== ''
            ? $this->paiseInput($this->late_fee_cap, 'late_fee_cap', __('Enter a valid late fee cap (e.g. 500), or leave it empty for no cap.'))
            : null;

        return [
            'name' => $this->stringInput($this->name),
            'dueDate' => $this->stringInput($this->due_date),
            'graceDays' => $this->wholeNumberInput($this->grace_days, 'grace_days', __('Grace days must be a whole number.')),
            'lateFeePaise' => $this->paiseInput($this->late_fee, 'late_fee', __('Enter a valid non-negative late fee amount (e.g. 250 or 250.50).'), blankDefault: 0),
            'lateFeeMode' => $lateFeeMode,
            'lateFeeCapPaise' => $lateFeeCapPaise,
            'sortOrder' => $this->wholeNumberInput($this->sort_order, 'sort_order', __('Sort order must be a whole number.')),
        ];
    }

    /**
     * Map action errors onto this form, showing the action's `late_fee_paise` error under the rupee input.
     */
    public function applyValidationException(ValidationException $exception): void
    {
        $this->resetValidation();

        foreach ($exception->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $this->addError(match ($field) {
                    'late_fee_paise' => 'late_fee',
                    'late_fee_cap_paise' => 'late_fee_cap',
                    default => $field,
                }, $message);
            }
        }
    }

    /**
     * Reset all form properties and validation errors back to defaults.
     */
    public function resetState(): void
    {
        $this->reset();
        $this->resetValidation();
    }
}
