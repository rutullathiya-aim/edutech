<?php

namespace App\Concerns;

use Illuminate\Validation\ValidationException;

trait AppliesActionValidation
{
    /**
     * Map action-level ValidationException field keys onto Livewire's form error bag.
     */
    public function applyValidationException(ValidationException $exception): void
    {
        $this->resetValidation();

        foreach ($exception->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $this->addError($field, $message);
            }
        }
    }
}
