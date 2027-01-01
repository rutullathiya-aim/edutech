<?php

namespace App\Livewire\Forms;

use App\Actions\Holidays\Concerns\ValidatesHolidayPayload;
use App\Concerns\AppliesActionValidation;
use App\Enums\HolidayType;
use App\Models\Holiday;
use Livewire\Form;

/**
 * Livewire form state and payload builder for creating and editing single-day or multi-day school holidays.
 *
 * @phpstan-import-type HolidayInput from ValidatesHolidayPayload
 */
class HolidayForm extends Form
{
    use AppliesActionValidation;

    /** Holiday start date in YYYY-MM-DD format. Not locked because it is bound with wire:model. */
    public mixed $starts_on = '';

    /** Optional holiday end date in YYYY-MM-DD format (defaults to starts_on when empty). Not locked because it is bound with wire:model. */
    public mixed $ends_on = '';

    /** Descriptive holiday name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Holiday classification (General or Vacation). Not locked because it is bound with wire:model. */
    public mixed $type = HolidayType::General->value;

    /**
     * Populate the form fields from an existing holiday.
     *
     * Callers reset the form first.
     */
    public function fillFromHoliday(Holiday $holiday): void
    {
        $this->starts_on = $holiday->starts_on->toDateString();
        $this->ends_on = $holiday->isMultiDay() ? $holiday->ends_on->toDateString() : '';
        $this->name = $holiday->name;
        $this->type = $holiday->type->value;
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
            'starts_on' => $this->starts_on,
            'ends_on' => $this->ends_on,
            'name' => $this->name,
            'type' => $this->type,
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
