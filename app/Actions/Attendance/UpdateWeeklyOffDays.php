<?php

namespace App\Actions\Attendance;

use App\Concerns\InteractsWithTenantActions;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateWeeklyOffDays
{
    use InteractsWithTenantActions;

    /**
     * Validate, normalize, and save the school's configured weekly off ISO weekdays (1 = Mon .. 7 = Sun).
     *
     * @param  array<array-key, mixed>  $days
     */
    public function handle(User $actor, array $days, mixed $expectedVersion = null): School
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'manageSettings', $school);

        $validated = Validator::make(
            ['weekly_off_days' => array_values($days)],
            [
                'weekly_off_days' => ['bail', 'present', 'array', 'max:6'],
                'weekly_off_days.*' => ['bail', 'integer', 'between:1,7', 'distinct'],
            ],
            [
                'weekly_off_days.max' => __('At least one day of the week must remain a working day.'),
                'weekly_off_days.*.between' => __('Weekly off days must use ISO weekday numbers from 1 (Monday) to 7 (Sunday).'),
                'weekly_off_days.*.distinct' => __('Duplicate weekly off days are not allowed.'),
            ],
        )->validate();

        /** @var list<mixed> $validatedDays */
        $validatedDays = $validated['weekly_off_days'];
        $normalized = School::normalizeWeeklyOffDays($validatedDays);

        $savedSchool = $this->transactionWithBackoff(function () use ($actor, $school, $normalized, $expectedVersion): School {
            $lockedSchool = $this->lockSchool($school->id);
            $this->authorizeLockedActor($actor, $school->id, 'manageSettings', $lockedSchool);

            if (! is_string($expectedVersion) || $expectedVersion === '') {
                throw ValidationException::withMessages([
                    'weekly_off_days' => __('A valid version token is required to update weekly off days.'),
                ]);
            }

            if (! hash_equals($lockedSchool->weeklyOffDaysVersionToken(), $expectedVersion)) {
                throw ValidationException::withMessages([
                    'weekly_off_days' => __('These settings were updated in another session. Refresh and try again.'),
                ]);
            }

            $oldDays = $lockedSchool->weeklyOffDays();

            if ($oldDays === $normalized) {
                return $lockedSchool;
            }

            $lockedSchool->weekly_off_days = $normalized;
            $lockedSchool->save();

            activity('school')
                ->causedBy($actor)
                ->performedOn($lockedSchool)
                ->event('weekly_off_days_updated')
                ->withProperties([
                    'old_weekly_off_days' => $oldDays,
                    'new_weekly_off_days' => $normalized,
                ])
                ->log('Updated weekly off days');

            return $lockedSchool->refresh();
        });

        CurrentSchool::set($savedSchool);

        return $savedSchool;
    }
}
