<?php

namespace App\Livewire\Forms;

use App\Actions\Schools\RegisterSchool;
use App\Concerns\AppliesActionValidation;
use Illuminate\Support\Str;
use Livewire\Form;

/**
 * @phpstan-import-type RegistrationInput from RegisterSchool
 */
class RegisterSchoolForm extends Form
{
    use AppliesActionValidation;

    public mixed $school_name = '';

    public mixed $state = '';

    public mixed $city = '';

    public mixed $board = '';

    public mixed $name = '';

    public mixed $email = '';

    public mixed $mobile = '';

    public mixed $password = '';

    public mixed $password_confirmation = '';

    public mixed $terms = false;

    /**
     * Get the email address trimmed and lowercased, as it will be stored.
     */
    public function normalizedEmail(): string
    {
        return is_string($this->email) ? Str::lower(trim($this->email)) : '';
    }

    /**
     * Build the raw payload for RegisterSchool while keeping field types intact for server validation.
     *
     * @return RegistrationInput
     */
    public function payload(): array
    {
        return [
            'school_name' => $this->school_name,
            'state' => $this->state,
            'city' => $this->city,
            'board' => $this->board,
            'name' => $this->name,
            'email' => $this->email,
            'mobile' => $this->mobile,
            'password' => $this->password,
            'password_confirmation' => $this->password_confirmation,
            'terms' => $this->terms,
        ];
    }

    /**
     * Clear both password fields so they are never sent back to the browser.
     */
    public function clearPasswords(): void
    {
        $this->reset('password', 'password_confirmation');
    }
}
