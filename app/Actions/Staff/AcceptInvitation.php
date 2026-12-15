<?php

namespace App\Actions\Staff;

use App\Concerns\InteractsWithTenantActions;
use App\Exceptions\InvalidInvitationException;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class AcceptInvitation
{
    use InteractsWithTenantActions;

    /**
     * Accept a pending staff invitation atomically for a logged-in user or new invitee account.
     *
     * @param  array{name: string, password: string}|null  $newAccountInput
     * @return array{user: User, school: School, membership: Membership, invitation: Invitation}
     */
    public function handle(
        #[SensitiveParameter] string $rawToken,
        ?User $actingUser = null,
        ?array $newAccountInput = null,
    ): array {
        if (trim($rawToken) === '') {
            throw new InvalidInvitationException;
        }

        return DB::transaction(function () use ($rawToken, $actingUser, $newAccountInput): array {
            $lockedInvitation = Invitation::withoutGlobalScope(SchoolScope::class)
                ->where('token_hash', Invitation::hashToken($rawToken))
                ->lockForUpdate()
                ->first();

            if (! $lockedInvitation instanceof Invitation || ! $lockedInvitation->isPending()) {
                throw new InvalidInvitationException;
            }

            $school = School::query()
                ->whereKey($lockedInvitation->school_id)
                ->first();

            if (! $school instanceof School || ! $school->isActive()) {
                throw new InvalidInvitationException;
            }

            $invitedEmail = $lockedInvitation->email;

            if (! is_string($invitedEmail) || trim($invitedEmail) === '') {
                throw new InvalidInvitationException;
            }

            $normalizedInvitedEmail = Str::lower(trim($invitedEmail));

            if ($actingUser instanceof User) {
                $user = User::query()
                    ->whereKey($actingUser->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (Str::lower(trim((string) $user->email)) !== $normalizedInvitedEmail) {
                    throw ValidationException::withMessages([
                        'invitation' => __('This invitation was sent to :email. Log out, sign in with that account, then open the invitation link again.', [
                            'email' => $lockedInvitation->maskedEmail(),
                        ]),
                    ]);
                }

                if ($user->email_verified_at === null) {
                    $user->email_verified_at = now();
                    $user->save();
                }

                $isNewAccount = false;
            } else {
                $existingUser = User::query()
                    ->where('email', $normalizedInvitedEmail)
                    ->lockForUpdate()
                    ->first();

                if ($existingUser instanceof User) {
                    throw ValidationException::withMessages([
                        'invitation' => __('You already have an account. Log in to accept.'),
                    ]);
                }

                /** @var array{name: string, password: string} $validatedAccount */
                $validatedAccount = Validator::make(
                    [
                        'name' => is_string($newAccountInput['name'] ?? null) ? trim($newAccountInput['name']) : '',
                        'password' => is_string($newAccountInput['password'] ?? null) ? $newAccountInput['password'] : '',
                    ],
                    [
                        'name' => ['bail', 'required', 'string', 'max:100'],
                        'password' => ['bail', 'required', 'string', Password::min(12)],
                    ],
                )->validate();

                $user = new User([
                    'name' => $validatedAccount['name'],
                    'email' => $normalizedInvitedEmail,
                    'password' => $validatedAccount['password'],
                ]);
                $user->email_verified_at = now();
                $user->save();

                $isNewAccount = true;
            }

            $previousTeamId = getPermissionsTeamId();

            return CurrentSchool::runFor($school, function () use ($school, $user, $lockedInvitation, $isNewAccount, $previousTeamId): array {
                try {
                    $existingMembership = Membership::query()
                        ->where('school_id', $school->id)
                        ->where('user_id', $user->id)
                        ->lockForUpdate()
                        ->first();

                    if ($existingMembership instanceof Membership) {
                        throw ValidationException::withMessages([
                            'invitation' => __('A membership already exists for this account in this school.'),
                        ]);
                    }

                    $membership = new Membership([
                        'joined_at' => now(),
                    ]);
                    $membership->school_id = $school->id;
                    $membership->user_id = $user->id;
                    $membership->save();

                    setPermissionsTeamId($school->id);
                    $user->unsetRelation('roles');
                    $user->unsetRelation('permissions');
                    $user->assignRole($lockedInvitation->role->value);
                    $user->unsetRelation('roles');
                    $user->unsetRelation('permissions');

                    $lockedInvitation->accept($user);

                    $properties = [
                        'role' => $lockedInvitation->role->value,
                        'email' => $lockedInvitation->maskedEmail(),
                        'actor_id' => $user->id,
                        'created_account' => $isNewAccount,
                    ];

                    if ($isNewAccount) {
                        $properties['terms_version'] = (string) config('schools.terms_version', '2026-11-01');
                        $properties['terms_accepted_at'] = now()->toIso8601String();
                    }

                    activity('staff')
                        ->causedBy($user)
                        ->performedOn($lockedInvitation)
                        ->event('invitation_accepted')
                        ->withProperties($properties)
                        ->log('Staff invitation accepted');

                    return [
                        'user' => $user,
                        'school' => $school,
                        'membership' => $membership,
                        'invitation' => $lockedInvitation,
                    ];
                } finally {
                    setPermissionsTeamId($previousTeamId);
                    $user->unsetRelation('roles');
                    $user->unsetRelation('permissions');
                }
            });
        }, self::TRANSACTION_ATTEMPTS);
    }
}
