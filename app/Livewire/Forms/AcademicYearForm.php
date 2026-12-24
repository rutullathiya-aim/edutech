<?php

namespace App\Livewire\Forms;

use App\Actions\AcademicYears\Concerns\ValidatesAcademicYearPayload;
use App\Concerns\AppliesActionValidation;
use App\Enums\AcademicYearStatus;
use App\Models\AcademicYear;
use Livewire\Form;

/**
 * Livewire form state and payload builder for creating, editing, and closing academic years.
 *
 * @phpstan-import-type AcademicYearInput from ValidatesAcademicYearPayload
 */
class AcademicYearForm extends Form
{
    use AppliesActionValidation;

    /** Academic year name in YYYY-YY format. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Start date in YYYY-MM-DD format. Not locked because it is bound with wire:model. */
    public mixed $starts_on = '';

    /** End date in YYYY-MM-DD format. Not locked because it is bound with wire:model. */
    public mixed $ends_on = '';

    /** Lifecycle status. Not locked because it is bound with wire:model. */
    public mixed $status = AcademicYearStatus::Open->value;

    /** Exact year name typed to confirm closing. Not locked because it is bound with wire:model. */
    public mixed $close_confirmation = '';

    /**
     * Populate the form fields from an existing academic year.
     *
     * Callers reset the form first.
     */
    public function fillFromYear(AcademicYear $academicYear): void
    {
        $this->name = $academicYear->name;
        $this->starts_on = $academicYear->starts_on->toDateString();
        $this->ends_on = $academicYear->ends_on->toDateString();
        $this->status = $academicYear->status()->value;
    }

    /**
     * Build the raw payload for the academic year actions while keeping types intact for server validation.
     *
     * @return AcademicYearInput
     */
    public function payload(?string $expectedVersion = null): array
    {
        $payload = [
            'name' => $this->name,
            'starts_on' => $this->starts_on,
            'ends_on' => $this->ends_on,
            'status' => $this->status,
            'close_confirmation' => $this->close_confirmation,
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
