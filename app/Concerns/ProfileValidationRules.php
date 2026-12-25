<?php

namespace App\Concerns;

use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Enums\IndianState;
use App\Models\User;
use App\Support\MobileNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, Unique|ValidationRule|array<mixed>|string>>
     */
    protected function profileRules(string|int|null $userId = null, bool $emailRequired = true): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => $this->emailRules($userId, required: $emailRequired),
            'mobile' => $this->mobileRules($userId),
            'photo' => ['bail', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'gender' => ['bail', 'nullable', 'string', Rule::enum(Gender::class)],
            'date_of_birth' => ['bail', 'nullable', 'date', 'before:today'],
            'blood_group' => ['bail', 'nullable', 'string', Rule::enum(BloodGroup::class)],
            'address_line' => ['bail', 'nullable', 'string', 'max:255'],
            'city' => ['bail', 'nullable', 'string', 'max:100'],
            'state' => ['bail', 'nullable', 'string', Rule::enum(IndianState::class)],
            'pincode' => ['bail', 'nullable', 'string', 'regex:/^[1-9][0-9]{5}$/'],
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * The regex rejects control characters and invisible direction marks that could disguise a name.
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['bail', 'required', 'string', 'max:255', 'regex:'.User::SAFE_NAME_REGEX];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * `filter` rejects addresses without a real domain (e.g. admin@localhost) and `spoof`
     * rejects look-alike Unicode characters (e.g. a Cyrillic "а" in gmail.com).
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function emailRules(string|int|null $userId = null, bool $required = true): array
    {
        return [
            'bail',
            $required ? 'required' : 'nullable',
            'string',
            'email:rfc,filter,spoof',
            'max:255',
            $userId === null
                ? Rule::unique(User::class)
                : Rule::unique(User::class)->ignore($userId),
        ];
    }

    /**
     * Get the validation rules used to validate user mobile numbers.
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function mobileRules(string|int|null $userId = null, bool $required = false): array
    {
        return [
            'bail',
            $required ? 'required' : 'nullable',
            'string',
            'regex:'.MobileNumber::REGEX,
            $userId === null
                ? Rule::unique(User::class, 'mobile')
                : Rule::unique(User::class, 'mobile')->ignore($userId),
        ];
    }
}
