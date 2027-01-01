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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create a new single-day or multi-day planned holiday within an open academic year of the active school.
 *
 * @phpstan-import-type HolidayInput from ValidatesHolidayPayload
 */
class CreateHoliday
{
    use InteractsWithHolidayActions, ValidatesHolidayPayload;

    /**
     * Message shown when attempting to add a holiday to a closed academic year.
     */
    public const string CLOSED_YEAR_MESSAGE = 'Holidays in a closed academic year cannot be added.';

    /**
     * Authorize, lock the school and target academic year, validate atomically, and create a new holiday.
     *
     * @param  HolidayInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School>
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): Holiday
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Holiday::class);

        $normalized = $this->normalizeHolidayInput($input);

        $createdHoliday = $this->transactionWithBackoff(function () use ($actor, $school, $normalized): Holiday {
            // Canonical lock order: school -> academic_year -> membership.
            $this->lockSchool($school->id);

            $lockedYear = null;

            if (is_string($normalized['academic_year_id']) && Str::isUlid($normalized['academic_year_id'])) {
                $lockedYear = $this->tryLockAcademicYearForHoliday($school->id, $normalized['academic_year_id']);
            }

            $this->authorizeLockedActor($actor, $school->id, 'create', Holiday::class);

            if ($lockedYear instanceof AcademicYear && $lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                ]);
            }

            $validated = $this->validateNormalizedHolidayPayload(
                $normalized,
                schoolId: $school->id,
                checkAcademicYear: ! $lockedYear instanceof AcademicYear,
            );

            /** @var AcademicYear $lockedYear Validation rejects any academic year ID that did not lock above. */
            $this->ensureRangeWithinAcademicYear($lockedYear, $validated['starts_on'], $validated['ends_on']);
            $this->ensureHolidayRangeAvailable($school->id, $validated['starts_on'], $validated['ends_on']);

            $createdHoliday = new Holiday([
                'academic_year_id' => $lockedYear->id,
                'starts_on' => $validated['starts_on'],
                'ends_on' => $validated['ends_on'],
                'name' => $validated['name'],
                'type' => $validated['type'],
            ]);
            $createdHoliday->school_id = $school->id;
            $createdHoliday->save();

            return $createdHoliday;
        });

        return $createdHoliday->refresh();
    }
}
