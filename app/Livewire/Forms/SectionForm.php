<?php

namespace App\Livewire\Forms;

use App\Actions\Sections\Concerns\ValidatesSectionPayload;
use App\Concerns\AppliesActionValidation;
use App\Models\Section;
use Livewire\Form;

/**
 * Livewire form state and payload builder for creating and editing class sections.
 *
 * @phpstan-import-type SectionInput from ValidatesSectionPayload
 */
class SectionForm extends Form
{
    use AppliesActionValidation;

    /** Selected class ULID. Not locked because it is bound with wire:model. */
    public mixed $class_id = '';

    /** Section name (e.g. A, B, Rose). Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Optional section student capacity. Not locked because it is bound with wire:model. */
    public mixed $capacity = '';

    /** Optional room label. Not locked because it is bound with wire:model. */
    public mixed $room = '';

    /** Optional class teacher user ULID. Not locked because it is bound with wire:model. */
    public mixed $class_teacher_user_id = '';

    /**
     * Populate the form fields from an existing section.
     *
     * Callers reset the form first.
     */
    public function fillFromSection(Section $section): void
    {
        $this->class_id = $section->class_id;
        $this->name = $section->name;
        $this->capacity = $section->capacity ?? '';
        $this->room = $section->room ?? '';
        $this->class_teacher_user_id = $section->class_teacher_user_id ?? '';
    }

    /**
     * Build the raw payload for the section actions while keeping types intact for server validation.
     *
     * @return SectionInput
     */
    public function payload(string $academicYearId, ?string $expectedVersion = null, bool $includeClassTeacher = true): array
    {
        $payload = [
            'academic_year_id' => $academicYearId,
            'class_id' => $this->class_id,
            'name' => $this->name,
            'capacity' => $this->capacity,
            'room' => $this->room,
        ];

        if ($includeClassTeacher) {
            $payload['class_teacher_user_id'] = $this->class_teacher_user_id;
        }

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
