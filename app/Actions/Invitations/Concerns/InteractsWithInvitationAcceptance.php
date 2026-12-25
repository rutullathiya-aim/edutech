<?php

namespace App\Actions\Invitations\Concerns;

use App\Concerns\ProfileValidationRules;
use App\Http\Middleware\EnsureSessionVersionIsCurrent;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Support\MobileNumber;
use App\Support\TenantPermissions;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Shared validation, verification, and school/permission scoping helpers for invitation acceptance actions.
 *
 * @phpstan-type AcceptedInvitationResult array{user: User, school: School, membership: Membership, invitation: Invitation}
 * @phpstan-type ValidatedNewAccount array{name: string, password: string, terms: bool}
 * @phpstan-type ValidatedRecovery array{mobile_field: 'confirm_mobile'|'mobile', normalized_mobile: string|null, raw_mobile: string, password: string}
 */
trait InteractsWithInvitationAcceptance
{
    use ProfileValidationRules;

    /**
     * Validate guest registration payload for creating a new invited user account.
     *
     * @param  array{name: string, password: string, terms?: bool}|null  $newAccountInput
     * @return ValidatedNewAccount
     */
    protected function validateNewAccountInput(#[SensitiveParameter] ?array $newAccountInput): array
    {
        /** @var ValidatedNewAccount */
        return Validator::make(
            [
                'name' => is_string($newAccountInput['name'] ?? null) ? trim($newAccountInput['name']) : '',
                'password' => is_string($newAccountInput['password'] ?? null) ? $newAccountInput['password'] : '',
                'terms' => $newAccountInput['terms'] ?? false,
            ],
            [
                'name' => $this->nameRules(),
                'password' => ['bail', 'required', 'string', Password::defaults()],
                'terms' => ['bail', 'accepted'],
            ],
        )->validate();
    }

    /**
     * Validate mobile-only parent recovery payload including Password::defaults().
     *
     * @param  array{mobile?: string, confirm_mobile?: string, password: string}|null  $recoveryInput
     * @return ValidatedRecovery
     */
    protected function validateRecoveryInput(#[SensitiveParameter] ?array $recoveryInput): array
    {
        $mobileField = array_key_exists('confirm_mobile', $recoveryInput ?? [])
            ? 'confirm_mobile'
            : (array_key_exists('mobile', $recoveryInput ?? []) ? 'mobile' : 'confirm_mobile');

        $rawMobile = is_string($recoveryInput['confirm_mobile'] ?? null)
            ? $recoveryInput['confirm_mobile']
            : (is_string($recoveryInput['mobile'] ?? null) ? $recoveryInput['mobile'] : '');

        $rawPassword = is_string($recoveryInput['password'] ?? null) ? $recoveryInput['password'] : '';

        /** @var array{password: string} $validated */
        $validated = Validator::make(
            [
                $mobileField => trim($rawMobile),
                'password' => $rawPassword,
            ],
            [
                $mobileField => ['bail', 'required', 'string'],
                'password' => ['bail', 'required', 'string', Password::defaults()],
            ],
        )->validate();

        return [
            'mobile_field' => $mobileField,
            'raw_mobile' => $rawMobile,
            'normalized_mobile' => MobileNumber::normalize($rawMobile),
            'password' => $validated['password'],
        ];
    }

    /**
     * Mark an unverified contact as verified during invitation acceptance, rotate remember_token,
     * and sign out the account's other sessions to mitigate account pre-hijacking.
     *
     * Bumping session_version signs out other sessions on every session driver
     * ({@see EnsureSessionVersionIsCurrent}); the calling request re-stamps its own session.
     * With the database driver the other session rows are also deleted immediately.
     *
     * @param  'email'|'mobile'  $channel
     */
    protected function verifyContactAndRevokeOtherSessions(
        User $user,
        string $channel,
        CarbonImmutable $now,
        ?string $exceptSessionId = null,
    ): bool {
        $column = $channel === 'email' ? 'email_verified_at' : 'mobile_verified_at';

        if ($user->{$column} !== null) {
            return false;
        }

        $user->{$column} = $now;
        $user->setRememberToken(Str::random(60));
        $user->session_version = $user->session_version + 1;
        $user->save();

        if (config('session.driver') === 'database') {
            /** @var string|null $connection */
            $connection = config('session.connection');
            /** @var string $table */
            $table = config('session.table', 'sessions');

            $query = DB::connection($connection)
                ->table($table)
                ->where('user_id', $user->id);

            if (is_string($exceptSessionId) && $exceptSessionId !== '') {
                $query->where('id', '!=', $exceptSessionId);
            }

            $query->delete();
        }

        return true;
    }

    /**
     * Reject an unexpected concurrent branch flip when network validation was intentionally performed outside locks.
     *
     * @throws ValidationException
     */
    protected function throwRetryableAcceptanceConflict(): never
    {
        throw ValidationException::withMessages([
            'invitation' => __('This invitation changed while processing. Please submit again.'),
        ]);
    }

    /**
     * Run a callback inside CurrentSchool and Spatie team context for the target school, restoring prior state safely.
     *
     * @param  callable(): AcceptedInvitationResult  $callback
     * @return AcceptedInvitationResult
     */
    protected function runWithSchoolPermissions(School $school, User $user, callable $callback): array
    {
        return CurrentSchool::runFor(
            $school,
            static fn (): array => TenantPermissions::runForSchool(
                $school->id,
                [$user],
                static fn (): array => $callback(),
                alwaysClearRelations: true,
            ),
        );
    }
}
