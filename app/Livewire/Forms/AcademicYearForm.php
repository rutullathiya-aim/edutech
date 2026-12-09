<?php

namespace App\Livewire\Forms;

use App\Actions\AcademicYears\Concerns\ValidatesAcademicYearPayload;
use App\Concerns\AppliesActionValidation;
use App\Enums\AcademicYearStatus;
use App\Models\AcademicYear;
use App\Support\IndianDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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

    /** Lifecycle status. Not locked because it is bound with wire:model.live. */
    public mixed $status = AcademicYearStatus::Open->value;

    /** Exact year name typed to confirm closing. Not locked because it is bound with wire:model. */
    public mixed $close_confirmation = '';

    /**
     * Clear any typed close confirmation and stale error when switching away from the Closed status.
     */
    public function updatedStatus(mixed $value): void
    {
        if ($value !== AcademicYearStatus::Closed->value) {
            $this->close_confirmation = '';
            $this->resetValidation('close_confirmation');
        }
    }

    /**
     * Populate the form fields from an existing academic year.
     */
    public function fillFromYear(AcademicYear $academicYear): void
    {
        $this->resetState();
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
     * Format the end date as dd/mm/yyyy when Current is selected on an academic year that ended before today.
     */
    public function endedWarningDate(CarbonInterface $today): ?string
    {
        if ($this->status !== AcademicYearStatus::Current->value || ! is_string($this->ends_on)) {
            return null;
        }

        $trimmedEnd = trim($this->ends_on);

        if ($trimmedEnd === '') {
            return null;
        }

        $parsedEnd = IndianDate::parseDatabaseDate($trimmedEnd);

        if (! $parsedEnd instanceof CarbonImmutable) {
            return null;
        }

        $todayString = $today->toDateString();
        $endString = $parsedEnd->toDateString();

        if ($endString >= $todayString) {
            return null;
        }

        return IndianDate::format($endString);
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
