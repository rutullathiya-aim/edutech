<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

class PasswordRequirements
{
    /**
     * Get the hint shown with new-password fields, using the minimum length the current password rules require.
     */
    public static function hint(): string
    {
        $minLength = (int) Password::default()->appliedRules()['min'];

        return __('At least :min characters. A short sentence is easy to remember.', ['min' => $minLength]);
    }
}
