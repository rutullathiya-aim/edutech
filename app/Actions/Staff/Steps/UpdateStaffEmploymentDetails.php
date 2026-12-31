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
 * Validate, persist, and audit employment detail changes inside a locked staff transaction: staff ID, joining date,
 * and qualification.
 *
 * Personal details such as date of birth and mobile stay on the user's own profile.
 *
 * @phpstan-import-type StaffInput from ValidatesStaffPayload
 *
 * @phpstan-type EmploymentChanges array{
 *     staff_code?: string,
 *     joined_at?: string,
 *     qualification?: string|null,
 * }
 */
final readonly class UpdateStaffEmploymentDetails
{
    use ValidatesStaffPayload;

    /**
     * Optional profile details that may be cleared, in the order they are logged.
     */
    private const array DETAIL_FIELDS = ['qualification'];

    /**
     * Validate school-owned employment fields before mutating roles or profile rows.
     *
     * @param  StaffInput  $input
     * @return EmploymentChanges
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

        $detailRules = $this->detailRules();

        foreach (self::DETAIL_FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                $rules[$field] = $detailRules[$field];
                $candidate[$field] = $this->normalizeDetail($input[$field]);
            }
        }

        if ($rules === []) {
            return [];
        }

        /** @var EmploymentChanges $validated */
        $validated = Validator::make(
            $candidate,
            $rules,
            $this->staffValidationMessages(),
            $this->staffValidationAttributes(),
        )->validate();

        foreach (self::DETAIL_FIELDS as $field) {
            if (array_key_exists($field, $candidate)) {
                $validated[$field] = $validated[$field] ?? null;
            }
        }

        return $validated;
    }

    /**
     * Determine which validated employment attributes actually differ from the locked staff profile.
     *
     * @param  EmploymentChanges  $validated
     * @return EmploymentChanges
     */
    public function resolveChanges(StaffProfile $lockedProfile, array $validated): array
    {
        $current = $this->profileSnapshot($lockedProfile);
        $changes = [];

        foreach ($validated as $field => $value) {
            if ($value !== $current[$field]) {
                $changes[$field] = $value;
            }
        }

        /** @var EmploymentChanges $changes */
        return $changes;
    }

    /**
     * Whether the input changes any optional profile detail, for refusing edits to a disabled staff member.
     *
     * @param  StaffInput  $input
     */
    public function detailsDifferFromProfile(StaffProfile $lockedProfile, array $input): bool
    {
        $current = $this->profileSnapshot($lockedProfile);

        foreach (self::DETAIL_FIELDS as $field) {
            if (array_key_exists($field, $input) && $this->normalizeDetail($input[$field]) !== $current[$field]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Persist validated employment field updates, translating staff_code unique races to ValidationException, and log the diff.
     *
     * @param  EmploymentChanges  $employmentChanges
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

        $oldValues = $this->profileSnapshot($lockedProfile);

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

        $newValues = $this->profileSnapshot($lockedProfile);

        $changedFields = [];
        foreach (array_keys($employmentChanges) as $field) {
            $changedFields[$field] = [
                'old' => $oldValues[$field],
                'new' => $newValues[$field],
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

    /**
     * Validation rules for the optional profile details.
     *
     * @return array<string, array<int, string>>
     */
    private function detailRules(): array
    {
        return [
            'qualification' => $this->staffQualificationRules(),
        ];
    }

    /**
     * Trim a detail input and treat a blank value as cleared.
     */
    private function normalizeDetail(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * The employment fields of a profile as stored scalars, for change detection and the audit log.
     *
     * @return array{staff_code: string, joined_at: string, qualification: string|null}
     */
    private function profileSnapshot(StaffProfile $profile): array
    {
        return [
            'staff_code' => $profile->staff_code,
            'joined_at' => $profile->joined_at->toDateString(),
            'qualification' => $profile->qualification,
        ];
    }
}
