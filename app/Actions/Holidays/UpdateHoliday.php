<?php

namespace App\Actions\Holidays;

use App\Actions\Holidays\Concerns\InteractsWithHolidayActions;
use App\Actions\Holidays\Concerns\ValidatesHolidayPayload;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing single-day or multi-day holiday within an open academic year of the active school.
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
     * Authorize, lock school/year/holiday rows, enforce date-range and concurrency rules, and update the holiday.
     *
     * @param  HolidayInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|AcademicYear|Holiday>
     * @throws ValidationException
     */
    public function handle(User $actor, Holiday $holiday, array $input): Holiday
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Holiday::class);

        if ($holiday->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Holiday::class, [$holiday->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $holiday);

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
                defaultStartsOn: $lockedHoliday->starts_on->toDateString(),
                defaultEndsOn: $lockedHoliday->ends_on->toDateString(),
                useDefaultEndsOn: true,
                defaultName: $lockedHoliday->name,
                defaultType: $lockedHoliday->type->value,
            );

            $rangeChanged = $normalized['starts_on'] !== $lockedHoliday->starts_on->toDateString()
                || $normalized['ends_on'] !== $lockedHoliday->ends_on->toDateString();

            $validated = $this->validateNormalizedHolidayPayload(
                $normalized,
                schoolId: $school->id,
                checkAcademicYear: false,
            );

            if ($rangeChanged) {
                $this->ensureRangeWithinAcademicYear($lockedYear, $validated['starts_on'], $validated['ends_on']);
                $this->ensureHolidayRangeAvailable(
                    $school->id,
                    $validated['starts_on'],
                    $validated['ends_on'],
                    $lockedHoliday->id,
                );
            }

            $lockedHoliday->fill([
                'starts_on' => $validated['starts_on'],
                'ends_on' => $validated['ends_on'],
                'name' => $validated['name'],
                'type' => $validated['type'],
            ]);

            $wasSaved = false;

            if ($lockedHoliday->isDirty()) {
                $lockedHoliday->save();
                $wasSaved = true;
            }

            return ['holiday' => $lockedHoliday, 'saved' => $wasSaved];
        });

        return $result['saved'] ? $result['holiday']->refresh() : $result['holiday'];
    }
}
