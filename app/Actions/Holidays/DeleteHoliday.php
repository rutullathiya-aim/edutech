<?php

namespace App\Actions\Holidays;

use App\Actions\Holidays\Concerns\InteractsWithHolidayActions;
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
 * Delete a planned holiday within an open academic year of the active school.
 */
class DeleteHoliday
{
    use InteractsWithHolidayActions;

    /**
     * Message shown when attempting to delete a holiday belonging to a closed academic year.
     */
    public const string CLOSED_YEAR_MESSAGE = 'Holidays in a closed academic year cannot be deleted.';

    /**
     * Delete a holiday inside an open academic year after verifying permissions and optimistic version.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|AcademicYear|Holiday>
     * @throws ValidationException
     */
    public function handle(User $actor, Holiday $holiday, ?string $expectedVersion = null): void
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Holiday::class);

        if ($holiday->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Holiday::class, [$holiday->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'delete', $holiday);

        $this->transactionWithBackoff(function () use ($actor, $school, $holiday, $expectedVersion): void {
            $this->lockSchool($school->id);
            $lockedYear = $this->lockAcademicYearForHoliday($school->id, $holiday->academic_year_id);
            $lockedHoliday = $this->lockHoliday($school->id, $holiday->id);
            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedHoliday);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                ]);
            }

            $this->ensureExpectedVersion($lockedHoliday, $expectedVersion);

            $lockedHoliday->delete();
        });
    }
}
