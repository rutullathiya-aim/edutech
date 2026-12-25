<?php

namespace App\Actions\GradeScales;

use App\Actions\GradeScales\Concerns\InteractsWithGradeScaleActions;
use App\Models\GradeScale;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Add the standard CBSE grade scale to a school, as the default scale when the school has none yet.
 */
class AddStandardGradeScale
{
    use InteractsWithGradeScaleActions;

    /**
     * Authorize, lock the school row, and add the standard scale for the active school.
     *
     * @throws ValidationException When the school already has a scale with the standard name.
     */
    public function handle(User $actor): GradeScale
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', GradeScale::class);

        try {
            $scale = $this->transactionWithBackoff(function () use ($actor, $school): GradeScale {
                $this->lockSchool($school->id);
                $this->authorizeLockedActor($actor, $school->id, 'create', GradeScale::class);

                $nameTaken = GradeScale::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $school->id)
                    ->where('name', GradeScale::STANDARD_NAME)
                    ->exists();

                if ($nameTaken) {
                    throw ValidationException::withMessages([
                        'name' => __('Another grade scale already has this name.'),
                    ]);
                }

                return $this->createScaleWithBands($school->id, GradeScale::STANDARD_NAME, GradeScale::STANDARD_BANDS, $actor);
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $scale->refresh();
    }

    /**
     * Add the standard scale as the default for a school being registered, inside the registration transaction.
     */
    public function forNewSchool(School $school, User $owner): GradeScale
    {
        return $this->createScaleWithBands($school->id, GradeScale::STANDARD_NAME, GradeScale::STANDARD_BANDS, $owner);
    }
}
