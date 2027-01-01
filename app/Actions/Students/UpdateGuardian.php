<?php

namespace App\Actions\Students;

use App\Actions\Guardians\UnlinkGuardianAccount;
use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Concerns\ValidatesStudentPayload;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateGuardian
{
    use InteractsWithStudentRecords, ValidatesStudentPayload;

    public function __construct(
        private UnlinkGuardianAccount $unlinkGuardianAccount = new UnlinkGuardianAccount,
    ) {}

    /**
     * Update a guardian's directory profile within the current school without mutating any linked user account.
     *
     * Requires the `expected_version` token read when the edit started, so concurrent edits are never silently overwritten.
     *
     * @param  array<string, mixed>  $input
     * @return array{guardian: Guardian, changed: bool, revoked_pending_invitation: bool}
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Guardian>
     * @throws ValidationException
     */
    public function handle(User $actor, Guardian $guardian, array $input): array
    {
        $school = CurrentSchool::getOrFail();

        if ($guardian->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardian->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $guardian);

        $normalized = $this->normalizeGuardianInput($input);

        return $this->transactionWithBackoff(function () use ($actor, $school, $guardian, $input, $normalized): array {
            $lockedSchool = $this->lockSchool($school->id);

            $lockedGuardian = Guardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereKey($guardian->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $lockedSchool->id, 'update', $lockedGuardian);
            $this->ensureExpectedVersion($lockedGuardian, $input['expected_version'] ?? null);

            $isPrimaryOnAnyStudent = StudentGuardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->where('guardian_id', $lockedGuardian->id)
                ->where('is_primary', true)
                ->exists();

            $payload = [
                'name' => array_key_exists('name', $input) ? $normalized['name'] : $lockedGuardian->name,
                'mobile' => array_key_exists('mobile', $input) ? $normalized['mobile'] : $lockedGuardian->mobile,
                'email' => array_key_exists('email', $input) ? $normalized['email'] : $lockedGuardian->email,
                'occupation' => array_key_exists('occupation', $input) ? $normalized['occupation'] : $lockedGuardian->occupation,
            ];

            $validated = Validator::make(
                $payload,
                $this->guardianProfileRules(mobileRequired: $isPrimaryOnAnyStudent),
                [
                    'mobile.required' => __('The primary guardian must have a mobile number.'),
                    'name.regex' => $this->guardianNameRegexMessage(),
                ],
            )->validate();

            $lockedGuardian->fill($validated);

            $revokedCount = $lockedGuardian->isDirty(['mobile', 'email'])
                ? $this->unlinkGuardianAccount->revokeOpenInvitations(
                    $actor,
                    $lockedSchool->id,
                    $lockedGuardian,
                    'guardian_contact_changed',
                )
                : 0;

            $changed = $lockedGuardian->isDirty();

            if ($changed) {
                $lockedGuardian->save();
            }

            return [
                'guardian' => $lockedGuardian->refresh(),
                'changed' => $changed,
                'revoked_pending_invitation' => $revokedCount > 0,
            ];
        });
    }

    /**
     * Require and verify the guardian version token so callers cannot silently overwrite concurrent edits.
     *
     * @throws ValidationException
     */
    private function ensureExpectedVersion(Guardian $lockedGuardian, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'guardian' => __('A valid version token is required to update this guardian.'),
            ]);
        }

        if (! hash_equals($lockedGuardian->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'guardian' => __('This guardian was updated in another session. Reopen the form and try again.'),
            ]);
        }
    }
}
