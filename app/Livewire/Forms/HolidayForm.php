<?php

namespace App\Livewire\Forms;

use App\Actions\Holidays\Concerns\ValidatesHolidayPayload;
use App\Concerns\AppliesActionValidation;
use App\Models\Holiday;
use Livewire\Form;

/**
 * Livewire form state and payload builder for creating and editing school holidays.
 *
 * @phpstan-import-type HolidayInput from ValidatesHolidayPayload
 */
class HolidayForm extends Form
{
    use AppliesActionValidation;

    /** Holiday date in YYYY-MM-DD format. Not locked because it is bound with wire:model. */
    public mixed $date = '';

    /** Descriptive holiday name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /**
     * Populate the form fields from an existing holiday.
     */
    public function fillFromHoliday(Holiday $holiday): void
    {
        $this->resetState();
        $this->date = $holiday->date->toDateString();
        $this->name = $holiday->name;
    }

    /**
     * Build the raw payload for the holiday actions while keeping types intact for server validation.
     *
     * @return HolidayInput
     */
    public function payload(string $academicYearId, ?string $expectedVersion = null): array
    {
        $payload = [
            'academic_year_id' => $academicYearId,
            'date' => $this->date,
            'name' => $this->name,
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
