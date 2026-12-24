<?php

namespace App\Actions\Staff\Steps;

use App\Actions\Staff\Concerns\ValidatesStaffPayload;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Validate, persist, and audit employment detail changes (staff ID, joining date) inside a locked staff transaction.
 *
 * @phpstan-import-type StaffInput from ValidatesStaffPayload
 */
final readonly class UpdateStaffEmploymentDetails
{
    use ValidatesStaffPayload;

    /**
     * Validate school-owned employment fields before mutating roles or profile rows.
     *
     * @param  StaffInput  $input
     * @return array{staff_code?: string, joined_at?: string}
     *
     * @throws ValidationException
     */
    public function validate(School $school, StaffProfile $lockedProfile, array $input): array
    {
        $rules = [];
        $candidate = [];

        if (array_key_exists('staff_code', $input)) {
            $normalizedCode = is_string($input['staff_code'])
                ? StaffProfile::normalizeStaffCode($input['staff_code'])
                : $input['staff_code'];

            if (! (is_string($normalizedCode) && $normalizedCode !== '' && $normalizedCode === $lockedProfile->staff_code)) {
                $rules['staff_code'] = $this->staffCodeRules($school->id, $lockedProfile->id);
                $candidate['staff_code'] = $normalizedCode;
            }
        }

        if (array_key_exists('joined_at', $input)) {
            $rules['joined_at'] = $this->staffJoinedAtRules();
            $candidate['joined_at'] = is_string($input['joined_at'])
                ? trim($input['joined_at'])
                : $input['joined_at'];
        }

        if ($rules === []) {
            return [];
        }

        /** @var array{staff_code?: string, joined_at?: string} $validated */
        $validated = Validator::make(
            $candidate,
            $rules,
            $this->staffValidationMessages(),
            $this->staffValidationAttributes(),
        )->validate();

        return $validated;
    }

    /**
     * Determine which validated employment attributes actually differ from the locked staff profile.
     *
     * @param  array{staff_code?: string, joined_at?: string}  $validated
     * @return array{staff_code?: string, joined_at?: string}
     */
    public function resolveChanges(StaffProfile $lockedProfile, array $validated): array
    {
        $changes = [];

        if (array_key_exists('staff_code', $validated) && $validated['staff_code'] !== $lockedProfile->staff_code) {
            $changes['staff_code'] = $validated['staff_code'];
        }

        if (array_key_exists('joined_at', $validated) && $validated['joined_at'] !== $lockedProfile->joined_at->toDateString()) {
            $changes['joined_at'] = $validated['joined_at'];
        }

        return $changes;
    }

    /**
     * Persist validated employment field updates, translating staff_code unique races to ValidationException, and log the diff.
     *
     * @param  array{staff_code?: string, joined_at?: string}  $employmentChanges
     *
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Membership $lockedMembership,
        StaffProfile $lockedProfile,
        array $employmentChanges,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('UpdateStaffEmploymentDetails must run inside an active database transaction.');
        }

        if ($employmentChanges === []) {
            return;
        }

        $oldValues = [
            'staff_code' => $lockedProfile->staff_code,
            'joined_at' => $lockedProfile->joined_at->toDateString(),
        ];

        try {
            $lockedProfile->fill($employmentChanges)->save();
        } catch (UniqueConstraintViolationException $exception) {
            $message = $exception->getMessage();

            if (
                array_key_exists('staff_code', $employmentChanges)
                && (
                    str_contains($message, 'staff_profiles_school_id_staff_code_unique')
                    || str_contains($message, 'staff_profiles.school_id, staff_profiles.staff_code')
                )
            ) {
                throw ValidationException::withMessages([
                    'staff_code' => __('The :attribute has already been taken.', ['attribute' => __('staff ID')]),
                ]);
            }

            throw $exception;
        }

        $newValues = [
            'staff_code' => $lockedProfile->staff_code,
            'joined_at' => $lockedProfile->joined_at->toDateString(),
        ];

        $changedFields = [];
        foreach (array_keys($employmentChanges) as $field) {
            $changedFields[$field] = [
                'old' => $oldValues[$field] ?? null,
                'new' => $newValues[$field] ?? null,
            ];
        }

        activity('staff')
            ->causedBy($actor)
            ->performedOn($lockedMembership)
            ->event('staff_updated')
            ->withProperties([
                'membership_id' => $lockedMembership->id,
                'staff_profile_id' => $lockedProfile->id,
                'target_user_id' => $lockedMembership->user_id,
                'changes' => $changedFields,
                'actor_id' => $actor->id,
            ])
            ->log('Staff employment details updated');
    }
}
