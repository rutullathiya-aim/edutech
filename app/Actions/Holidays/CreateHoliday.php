<?php

namespace App\Actions\Holidays;

use App\Actions\Holidays\Concerns\InteractsWithHolidayActions;
use App\Actions\Holidays\Concerns\ValidatesHolidayPayload;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create a new planned holiday within an open academic year of the active school.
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
     */
    public function handle(User $actor, array $input): Holiday
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Holiday::class);

        $normalized = $this->normalizeHolidayInput($input);

        try {
            $createdHoliday = $this->transactionWithBackoff(function () use ($actor, $school, $normalized): Holiday {
                $this->lockSchool($school->id);
                $this->authorizeLockedActor($actor, $school->id, 'create', Holiday::class);

                $lockedYear = null;

                if (is_string($normalized['academic_year_id']) && Str::isUlid($normalized['academic_year_id'])) {
                    $lockedYear = $this->tryLockAcademicYearForHoliday($school->id, $normalized['academic_year_id']);

                    if ($lockedYear instanceof AcademicYear && $lockedYear->isClosed()) {
                        throw ValidationException::withMessages([
                            'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                        ]);
                    }
                }

                $validated = $this->validateNormalizedHolidayPayload($normalized, schoolId: $school->id);

                $lockedYear ??= $this->lockAcademicYearForHoliday($school->id, $validated['academic_year_id']);

                if ($lockedYear->isClosed()) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                    ]);
                }

                $this->ensureDateWithinAcademicYear($lockedYear, $validated['date']);
                $this->ensureHolidayDateAvailable($school->id, $validated['date']);

                $createdHoliday = new Holiday([
                    'academic_year_id' => $lockedYear->id,
                    'date' => $validated['date'],
                    'name' => $validated['name'],
                ]);
                $createdHoliday->school_id = $school->id;
                $createdHoliday->save();

                return $createdHoliday;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'date' => __('A holiday is already recorded for this date.'),
            ]);
        }

        return $createdHoliday->refresh();
    }
}
