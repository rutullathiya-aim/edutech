<?php

namespace App\Livewire\Forms;

use App\Actions\Subjects\Concerns\ValidatesSubjectPayload;
use App\Concerns\AppliesActionValidation;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Models\Subject;
use Livewire\Form;

/**
 * Livewire form state and payload builder for creating and editing school subjects.
 *
 * @phpstan-import-type SubjectInput from ValidatesSubjectPayload
 */
class SubjectForm extends Form
{
    use AppliesActionValidation;

    /** Subject name. Not locked because it is bound with wire:model. */
    public mixed $name = '';

    /** Optional subject code. Not locked because it is bound with wire:model. */
    public mixed $code = '';

    /** Subject category (Scholastic or Co-Scholastic). Not locked because it is bound with wire:model. */
    public mixed $kind = SubjectKind::Scholastic->value;

    /** Lifecycle status (Active or Inactive). Not locked because it is bound with wire:model. */
    public mixed $status = SubjectStatus::Active->value;

    /**
     * Populate the form fields from an existing subject.
     *
     * Callers reset the form first.
     */
    public function fillFromSubject(Subject $subject): void
    {
        $this->name = $subject->name;
        $this->code = $subject->code ?? '';
        $this->kind = $subject->kind->value;
        $this->status = $subject->status->value;
    }

    /**
     * Build the raw payload for the subject actions while keeping types intact for server validation.
     *
     * @return SubjectInput
     */
    public function payload(?string $expectedVersion = null, ?SubjectStatus $forcedStatus = null): array
    {
        $payload = [
            'name' => $this->name,
            'code' => $this->code,
            'kind' => $this->kind,
            'status' => $forcedStatus instanceof SubjectStatus ? $forcedStatus->value : $this->status,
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
