<?php

namespace App\Concerns;

use App\Support\Money;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Turn untyped Livewire form input into the scalar types an action expects, reporting bad input as field errors.
 *
 * Form properties are typed `mixed` so a tampered request cannot cause a TypeError; these helpers do the typing.
 */
trait NormalizesFormInput
{
    /**
     * Read a text input, treating anything that is not a string as empty.
     */
    protected function stringInput(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Read a checkbox input, treating anything other than true as unchecked.
     */
    protected function booleanInput(mixed $value): bool
    {
        return $value === true;
    }

    /**
     * Read a whole-number input or fail with a field error.
     *
     * @throws ValidationException
     */
    protected function wholeNumberInput(mixed $value, string $field, string $message): int
    {
        if (is_int($value)) {
            return $value;
        }

        $parsed = is_string($value) ? filter_var(trim($value), FILTER_VALIDATE_INT) : false;

        if ($parsed === false) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $parsed;
    }

    /**
     * Read a rupee amount as paise, using the given default for a blank input, or fail with a field error.
     *
     * @throws ValidationException
     */
    protected function paiseInput(mixed $value, string $field, string $message, ?int $blankDefault = null): int
    {
        $trimmed = is_string($value) ? trim($value) : '';

        if ($trimmed === '' && $blankDefault !== null) {
            return $blankDefault;
        }

        try {
            return Money::toPaise($trimmed);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
