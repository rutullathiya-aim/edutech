<?php

namespace App\Livewire\Forms;

use App\Concerns\AppliesActionValidation;
use App\Concerns\NormalizesFormInput;
use App\Enums\ConcessionKind;
use App\Models\ConcessionType;
use App\Support\Money;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

/**
 * Livewire form state and typed argument builder for creating and editing school concession types.
 */
class ConcessionTypeForm extends Form
{
    use AppliesActionValidation, NormalizesFormInput;

    /** Concession name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Percentage or fixed amount. Not locked because it is bound with wire:model.live. */
    public mixed $kind = ConcessionKind::Percent->value;

    /** Percentage (such as 12.5) or rupee amount per instalment. Not locked because it is bound with wire:model. */
    public mixed $value = '';

    /** Fee head ULIDs covered by the concession. Not locked because it is bound with wire:model. */
    public mixed $fee_head_ids = [];

    /** Whether the concession can be assigned to students. Not locked because it is bound with wire:model. */
    public mixed $is_active = true;

    /**
     * Populate the form fields from an existing concession type.
     *
     * Callers reset the form first.
     */
    public function fillFromConcessionType(ConcessionType $concessionType): void
    {
        $this->name = $concessionType->name;
        $this->kind = $concessionType->kind->value;
        $this->value = $concessionType->kind === ConcessionKind::Percent
            ? ConcessionType::basisPointsToPercentInput($concessionType->value)
            : Money::toRupeeInput($concessionType->value);
        $this->fee_head_ids = $concessionType->fee_head_ids;
        $this->is_active = $concessionType->is_active;
    }

    /**
     * Determine whether the form currently describes a percentage concession.
     */
    public function isPercent(): bool
    {
        return $this->kind !== ConcessionKind::FixedPaise->value;
    }

    /**
     * Build the typed SaveConcessionType arguments, reporting malformed input under this form's field names.
     *
     * @return array{name: string, kind: ConcessionKind, value: int, feeHeadIds: list<string>, isActive: bool}
     *
     * @throws ValidationException
     */
    public function actionArguments(): array
    {
        $kind = is_string($this->kind) ? ConcessionKind::tryFrom($this->kind) : null;

        if (! $kind instanceof ConcessionKind) {
            throw ValidationException::withMessages([
                'kind' => __('Choose a discount type.'),
            ]);
        }

        $value = $kind === ConcessionKind::Percent
            ? $this->basisPointsInput($this->value)
            : $this->paiseInput($this->value, 'value', __('Enter a valid rupee amount (e.g. 500 or 500.50).'));

        $feeHeadIds = is_array($this->fee_head_ids)
            ? array_values(array_filter($this->fee_head_ids, 'is_string'))
            : [];

        return [
            'name' => $this->stringInput($this->name),
            'kind' => $kind,
            'value' => $value,
            'feeHeadIds' => $feeHeadIds,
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

    /**
     * Parse a percentage such as "10" or "12.5" into integer basis points without floating-point math.
     *
     * @throws ValidationException
     */
    private function basisPointsInput(mixed $value): int
    {
        $normalized = is_string($value) ? trim(str_replace('%', '', $value)) : '';

        if (preg_match('/^(\d{1,6})(?:\.(\d{1,2}))?$/', $normalized, $matches) !== 1) {
            throw ValidationException::withMessages([
                'value' => __('Enter a percentage between 0.01 and 100 (up to 2 decimal places).'),
            ]);
        }

        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }
}
