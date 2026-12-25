<?php

namespace App\Livewire\Forms;

use App\Concerns\AppliesActionValidation;
use App\Concerns\NormalizesFormInput;
use App\Enums\FeeHeadAppliesTo;
use App\Models\FeeHead;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

/**
 * Livewire form state and typed argument builder for creating and editing school fee heads.
 */
class FeeHeadForm extends Form
{
    use AppliesActionValidation, NormalizesFormInput;

    /** Fee head name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Short fee head code. Not locked because it is bound with wire:model. */
    public mixed $code = '';

    /** Which students the head applies to. Not locked because it is bound with wire:model. */
    public mixed $applies_to = FeeHeadAppliesTo::All->value;

    /** Whether the head is assigned per student. Not locked because it is bound with wire:model. */
    public mixed $is_optional = false;

    /** Display order. Not locked because it is bound with wire:model. */
    public mixed $sort_order = 1;

    /** Whether the head can be used for new charges. Not locked because it is bound with wire:model. */
    public mixed $is_active = true;

    /**
     * Populate the form fields from an existing fee head.
     *
     * Callers reset the form first.
     */
    public function fillFromFeeHead(FeeHead $feeHead): void
    {
        $this->name = $feeHead->name;
        $this->code = $feeHead->code;
        $this->applies_to = $feeHead->applies_to->value;
        $this->is_optional = $feeHead->is_optional;
        $this->sort_order = $feeHead->sort_order;
        $this->is_active = $feeHead->is_active;
    }

    /**
     * Build the typed SaveFeeHead arguments, reporting malformed input under this form's field names.
     *
     * @return array{name: string, code: string, appliesTo: FeeHeadAppliesTo, isOptional: bool, sortOrder: int, isActive: bool}
     *
     * @throws ValidationException
     */
    public function actionArguments(): array
    {
        $appliesTo = is_string($this->applies_to) ? FeeHeadAppliesTo::tryFrom($this->applies_to) : null;

        if (! $appliesTo instanceof FeeHeadAppliesTo) {
            throw ValidationException::withMessages([
                'applies_to' => __('Choose who this fee head applies to.'),
            ]);
        }

        return [
            'name' => $this->stringInput($this->name),
            'code' => $this->stringInput($this->code),
            'appliesTo' => $appliesTo,
            'isOptional' => $this->booleanInput($this->is_optional),
            'sortOrder' => $this->wholeNumberInput($this->sort_order, 'sort_order', __('Sort order must be a whole number.')),
            'isActive' => $this->booleanInput($this->is_active),
        ];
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
