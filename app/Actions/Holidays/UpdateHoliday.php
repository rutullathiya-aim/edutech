<?php

namespace App\Actions\Holidays;

use App\Actions\Holidays\Concerns\InteractsWithHolidayActions;
use App\Actions\Holidays\Concerns\ValidatesHolidayPayload;
use App\Models\Holiday;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing planned holiday within an open academic year of the active school.
 *
 * @phpstan-import-type HolidayInput from ValidatesHolidayPayload
 */
class UpdateHoliday
{
    use InteractsWithHolidayActions, ValidatesHolidayPayload;

    /**
     * Message shown when attempting to edit a holiday belonging to a closed academic year.
     */
    public const string CLOSED_YEAR_MESSAGE = 'Holidays in a closed academic year cannot be edited.';

    /**
     * Authorize, lock school/year/holiday rows, enforce date and concurrency rules, and update the holiday.
     *
     * @param  HolidayInput  $input
     */
    public function handle(User $actor, Holiday $holiday, array $input): Holiday
    {
        $school = CurrentSchool::getOrFail();

        if ($holiday->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Holiday::class, [$holiday->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $holiday);

        try {
            /** @var array{holiday: Holiday, saved: bool} $result */
            $result = $this->transactionWithBackoff(function () use ($actor, $school, $holiday, $input): array {
                $this->lockSchool($school->id);
                $lockedYear = $this->lockAcademicYearForHoliday($school->id, $holiday->academic_year_id);
                $lockedHoliday = $this->lockHoliday($school->id, $holiday->id);
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedHoliday);

                if ($lockedYear->isClosed()) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                    ]);
                }

                $this->ensureExpectedVersion($lockedHoliday, $input['expected_version'] ?? null);

                // Academic year stays immutable on update so holidays remain bounded to their original year.
                $updateInput = $input;
                $updateInput['academic_year_id'] = $lockedHoliday->academic_year_id;

                $normalized = $this->normalizeHolidayInput(
                    $updateInput,
                    defaultAcademicYearId: $lockedHoliday->academic_year_id,
                    defaultDate: $lockedHoliday->date->toDateString(),
                    defaultName: $lockedHoliday->name,
                );

                $dateChanged = array_key_exists('date', $input) && $normalized['date'] !== $lockedHoliday->date->toDateString();

                $validated = $this->validateNormalizedHolidayPayload(
                    $normalized,
                    ignoreHolidayId: $lockedHoliday->id,
                    schoolId: $school->id,
                    checkAcademicYear: false,
                    checkDateUniqueness: $dateChanged,
                );

                if ($dateChanged) {
                    $this->ensureDateWithinAcademicYear($lockedYear, $validated['date']);
                    $this->ensureHolidayDateAvailable($school->id, $validated['date'], $lockedHoliday->id);
                }

                $lockedHoliday->fill([
                    'date' => $validated['date'],
                    'name' => $validated['name'],
                ]);

                $wasSaved = false;

                if ($lockedHoliday->isDirty()) {
                    $lockedHoliday->save();
                    $wasSaved = true;
                }

                return ['holiday' => $lockedHoliday, 'saved' => $wasSaved];
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'date' => __('A holiday is already recorded for this date.'),
            ]);
        }

        return $result['saved'] ? $result['holiday']->refresh() : $result['holiday'];
    }
}
