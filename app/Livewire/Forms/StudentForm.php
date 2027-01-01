<?php

namespace App\Livewire\Forms;

use App\Concerns\AppliesActionValidation;
use App\Enums\Gender;
use App\Models\Student;
use Livewire\Form;

/**
 * Livewire form state, hydration, and payload builder for admitting and editing student profiles.
 */
class StudentForm extends Form
{
    use AppliesActionValidation;

    /**
     * Attribute names routed to this Form object's error bag.
     *
     * @var list<string>
     */
    public const array PROFILE_FIELDS = [
        'admission_no',
        'admission_date',
        'name',
        'date_of_birth',
        'gender',
        'nationality',
        'mother_tongue',
        'blood_group',
        'address_line',
        'city',
        'state',
        'pincode',
        'previous_school',
        'previous_tc_no',
        'social_category',
        'religion',
        'apaar_id',
        'pen',
        'aadhaar_last4',
        'correction_reason',
        'student',
    ];

    /** Student admission number. Not locked because bound with wire:model. */
    public mixed $admission_no = '';

    /** Student admission date as Y-m-d from the date picker. Not locked because bound with wire:model. */
    public mixed $admission_date = '';

    /** Student full name. Not locked because bound with wire:model. */
    public mixed $name = '';

    /** Student date of birth as Y-m-d from the date picker. Not locked because bound with wire:model. */
    public mixed $date_of_birth = '';

    /** Student gender enum value. Not locked because bound with wire:model. */
    public mixed $gender = Gender::Male->value;

    /** Student nationality. Not locked because bound with wire:model. */
    public mixed $nationality = 'Indian';

    /** Student mother tongue. Not locked because bound with wire:model. */
    public mixed $mother_tongue = '';

    /** Student blood group enum value. Not locked because bound with wire:model. */
    public mixed $blood_group = '';

    /** Street address line. Not locked because bound with wire:model. */
    public mixed $address_line = '';

    /** City or village name. Not locked because bound with wire:model. */
    public mixed $city = '';

    /** Indian state or UT enum value. Not locked because bound with wire:model. */
    public mixed $state = '';

    /** 6-digit Indian PIN code. Not locked because bound with wire:model. */
    public mixed $pincode = '';

    /** Previous school name. Not locked because bound with wire:model. */
    public mixed $previous_school = '';

    /** Previous transfer certificate number. Not locked because bound with wire:model. */
    public mixed $previous_tc_no = '';

    /** Statutory social category (sensitive). Not locked because bound with wire:model. */
    public mixed $social_category = '';

    /** Religion (sensitive). Not locked because bound with wire:model. */
    public mixed $religion = '';

    /** 12-digit APAAR ID (sensitive). Not locked because bound with wire:model. */
    public mixed $apaar_id = '';

    /** 11-digit UDISE+ PEN (sensitive). Not locked because bound with wire:model. */
    public mixed $pen = '';

    /** Last 4 digits of Aadhaar (sensitive). Not locked because bound with wire:model. */
    public mixed $aadhaar_last4 = '';

    /** Why the name or date of birth is being corrected (editing only). Not locked because bound with wire:model. */
    public mixed $correction_reason = '';

    /**
     * Prepare default values when admitting a new student.
     */
    public function fillDefaults(string $suggestedAdmissionNo, string $defaultAdmissionDate): void
    {
        $this->resetState();
        $this->admission_no = $suggestedAdmissionNo;
        $this->admission_date = $defaultAdmissionDate;
    }

    /**
     * Populate the form fields from an existing Student record, loading sensitive columns only when permitted.
     */
    public function fillFromStudent(Student $student, bool $includeSensitive): void
    {
        $this->resetState();
        $this->admission_no = $student->admission_no;
        $this->admission_date = $student->admission_date->toDateString();
        $this->name = $student->name;
        $this->date_of_birth = $student->date_of_birth->toDateString();
        $this->gender = $student->gender->value;
        $this->nationality = $student->nationality;
        $this->mother_tongue = $student->mother_tongue ?? '';
        $this->blood_group = $student->blood_group->value ?? '';
        $this->address_line = $student->address_line ?? '';
        $this->city = $student->city ?? '';
        $this->state = $student->state->value ?? '';
        $this->pincode = $student->pincode ?? '';
        $this->previous_school = $student->previous_school ?? '';
        $this->previous_tc_no = $student->previous_tc_no ?? '';

        if ($includeSensitive) {
            $this->social_category = $student->social_category->value ?? '';
            $this->religion = $student->religion->value ?? '';
            $this->apaar_id = $student->apaar_id ?? '';
            $this->pen = $student->pen ?? '';
            $this->aadhaar_last4 = $student->aadhaar_last4 ?? '';
        }
    }

    /**
     * Build the raw payload for AdmitStudent and UpdateStudent while preserving types for server validation.
     *
     * @return array<string, mixed>
     */
    public function profilePayload(bool $includeSensitive, ?string $expectedVersion = null): array
    {
        $payload = [
            'admission_no' => $this->admission_no,
            'admission_date' => $this->admission_date,
            'name' => $this->name,
            'date_of_birth' => $this->date_of_birth,
            'gender' => $this->gender,
            'nationality' => $this->nationality,
            'mother_tongue' => $this->mother_tongue,
            'blood_group' => $this->blood_group,
            'address_line' => $this->address_line,
            'city' => $this->city,
            'state' => $this->state,
            'pincode' => $this->pincode,
            'previous_school' => $this->previous_school,
            'previous_tc_no' => $this->previous_tc_no,
        ];

        if ($includeSensitive) {
            $payload['social_category'] = $this->social_category;
            $payload['religion'] = $this->religion;
            $payload['apaar_id'] = $this->apaar_id;
            $payload['pen'] = $this->pen;
            $payload['aadhaar_last4'] = $this->aadhaar_last4;
        }

        if ($expectedVersion !== null) {
            $payload['expected_version'] = $expectedVersion;
            $payload['correction_reason'] = $this->correction_reason;
        }

        return $payload;
    }

    /**
     * Reset all form fields and clear validation errors back to defaults.
     */
    public function resetState(): void
    {
        $this->reset();
        $this->resetValidation();
    }
}
