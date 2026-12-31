<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use App\Support\MobileNumber;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): User
    {
        $rawName = $input['name'] ?? null;
        $rawEmail = $input['email'] ?? null;
        $rawMobile = $input['mobile'] ?? null;

        $normalized = [
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
            'email' => is_string($rawEmail) ? Str::lower(trim($rawEmail)) : $rawEmail,
            'mobile' => is_string($rawMobile)
                ? (trim($rawMobile) !== '' ? MobileNumber::normalize($rawMobile) : null)
                : $rawMobile,
            'password' => $input['password'] ?? null,
            'password_confirmation' => $input['password_confirmation'] ?? null,
        ];

        /** @var array{name: string, email: string, mobile?: string|null, password: string} $validated */
        $validated = Validator::make($normalized, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'mobile' => $validated['mobile'] ?? null,
            'password' => $validated['password'],
        ]);
    }
}
