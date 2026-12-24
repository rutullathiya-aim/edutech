<?php

namespace App\Actions\Schools;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Concerns\SchoolValidationRules;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\MobileNumber;
use App\Support\TenantPermissions;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type RegistrationInput array{
 *     school_name?: mixed,
 *     state?: mixed,
 *     city?: mixed,
 *     board?: mixed,
 *     name?: mixed,
 *     email?: mixed,
 *     mobile?: mixed,
 *     password?: mixed,
 *     password_confirmation?: mixed,
 *     terms?: mixed,
 * }
 */
class RegisterSchool
{
    use PasswordValidationRules, ProfileValidationRules, SchoolValidationRules;

    /**
     * How many times a registration transaction runs when the database reports a deadlock or lock wait timeout.
     */
    private const int TRANSACTION_ATTEMPTS = 3;

    /**
     * Validate, normalize, and register a new school, owner user, active membership, Owner role, and audit entry.
     *
     * @param  RegistrationInput  $input
     * @param  string|null  $ipAddress  The IP the terms were accepted from, kept as proof of consent.
     * @param  string|null  $userAgent  The browser the terms were accepted in, kept as proof of consent.
     * @return array{user: User, school: School}
     *
     * @throws ValidationException
     */
    public function handle(array $input, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        $validated = $this->validateRegistrationPayload($input);

        /** @var array{user: User, school: School} $result */
        $result = DB::transaction(function () use ($validated, $ipAddress, $userAgent): array {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'mobile' => $validated['mobile'],
                'password' => $validated['password'],
            ]);

            $school = new School([
                'name' => $validated['school_name'],
                'state' => $validated['state'],
                'city' => $validated['city'],
                'board' => $validated['board'],
            ]);
            $school->status = SchoolStatus::Trial;
            $trialDays = (int) config('schools.trial_days', 30);
            $school->trial_ends_at = now()->addDays($trialDays)->endOfDay()->startOfSecond();
            $school->save();

            $membership = new Membership([
                'joined_at' => now(),
            ]);
            $membership->user_id = $user->id;
            $school->memberships()->save($membership);

            $staffProfile = new StaffProfile([
                'joined_at' => $membership->joined_at->toDateString(),
            ]);
            $staffProfile->school_id = $school->id;
            $membership->staffProfile()->save($staffProfile);

            TenantPermissions::runForSchool(
                $school->id,
                [$user],
                static function () use ($user): void {
                    $user->assignRole(SchoolRole::Owner->value);
                },
                alwaysClearRelations: true,
            );

            activity('school')
                ->causedBy($user)
                ->performedOn($school)
                ->event('school_registered')
                ->withProperties([
                    'terms_version' => (string) config('schools.terms_version', '2026-11-01'),
                    'terms_accepted_at' => now()->toIso8601String(),
                    'terms_accepted_ip' => $ipAddress,
                    'terms_accepted_user_agent' => $userAgent === null ? null : Str::limit($userAgent, 500, ''),
                ])
                ->log('School registered');

            return [
                'user' => $user,
                'school' => $school,
            ];
        }, self::TRANSACTION_ATTEMPTS);

        event(new Registered($result['user']));

        return $result;
    }

    /**
     * Safely normalize and validate untrusted school registration inputs.
     *
     * @param  RegistrationInput  $input
     * @return array{
     *     school_name: string,
     *     state: string,
     *     city: string,
     *     board: string|null,
     *     name: string,
     *     email: string,
     *     mobile: string,
     *     password: string,
     * }
     *
     * @throws ValidationException
     */
    private function validateRegistrationPayload(array $input): array
    {
        $rawSchoolName = $input['school_name'] ?? null;
        $rawState = $input['state'] ?? null;
        $rawCity = $input['city'] ?? null;
        $rawBoard = $input['board'] ?? null;
        $rawName = $input['name'] ?? null;
        $rawEmail = $input['email'] ?? null;
        $rawMobile = $input['mobile'] ?? null;

        $payload = [
            'school_name' => is_string($rawSchoolName) ? trim($rawSchoolName) : $rawSchoolName,
            'state' => is_string($rawState) ? (trim($rawState) !== '' ? trim($rawState) : null) : $rawState,
            'city' => is_string($rawCity) ? trim($rawCity) : $rawCity,
            'board' => is_string($rawBoard) ? (trim($rawBoard) !== '' ? trim($rawBoard) : null) : $rawBoard,
            'name' => is_string($rawName) ? trim($rawName) : $rawName,
            'email' => is_string($rawEmail) ? Str::lower(trim($rawEmail)) : $rawEmail,
            'mobile' => is_string($rawMobile)
                ? (trim($rawMobile) !== '' ? MobileNumber::normalize($rawMobile) : null)
                : $rawMobile,
            'password' => $input['password'] ?? null,
            'password_confirmation' => $input['password_confirmation'] ?? null,
            'terms' => $input['terms'] ?? null,
        ];

        /**
         * @var array{
         *     school_name: string,
         *     state: string,
         *     city: string,
         *     board: string|null,
         *     name: string,
         *     email: string,
         *     mobile: string,
         *     password: string,
         * } $validated
         */
        $validated = Validator::make($payload, [
            'school_name' => $this->schoolNameRules(),
            'state' => $this->schoolStateRules(required: true),
            'city' => $this->schoolCityRules(required: true),
            'board' => $this->schoolBoardRules(),
            'name' => $this->nameRules(),
            'email' => $this->emailRules(),
            'mobile' => $this->mobileRules(required: true),
            'password' => $this->passwordRules(),
            'terms' => ['bail', 'accepted'],
        ])->validate();

        return $validated;
    }
}
