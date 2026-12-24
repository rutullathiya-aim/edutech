<?php

namespace App\Livewire\Forms;

use App\Actions\Classes\Concerns\ValidatesClassPayload;
use App\Concerns\AppliesActionValidation;
use App\Enums\SchoolClassStatus;
use App\Models\SchoolClass;
use Livewire\Form;

/**
 * Livewire form state and payload builder for creating and editing school classes.
 *
 * @phpstan-import-type ClassInput from ValidatesClassPayload
 */
class SchoolClassForm extends Form
{
    use AppliesActionValidation;

    /** Class name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Optional short name. Not locked because it is bound with wire:model. */
    public mixed $short_name = '';

    /** Sort order (optional on create, required on edit). Not locked because it is bound with wire:model. */
    public mixed $sort_order = '';

    /** Lifecycle status. Not locked because it is bound with wire:model. */
    public mixed $status = SchoolClassStatus::Active->value;

    /**
     * Populate the form fields from an existing class.
     *
     * Callers reset the form first.
     */
    public function fillFromClass(SchoolClass $schoolClass): void
    {
        $this->name = $schoolClass->name;
        $this->short_name = $schoolClass->short_name ?? '';
        $this->sort_order = $schoolClass->sort_order;
        $this->status = $schoolClass->status->value;
    }

    /**
     * Build the raw payload for the class actions while keeping types intact for server validation.
     *
     * @return ClassInput
     */
    public function payload(?string $expectedVersion = null, ?SchoolClassStatus $forcedStatus = null): array
    {
        $payload = [
            'name' => $this->name,
            'short_name' => $this->short_name,
            'sort_order' => $this->sort_order,
            'status' => $forcedStatus instanceof SchoolClassStatus ? $forcedStatus->value : $this->status,
        ];

        if ($expectedVersion !== null) {
            $payload['expected_version'] = $expectedVersion;
        }

        return $payload;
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
