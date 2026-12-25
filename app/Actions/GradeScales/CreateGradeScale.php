<?php

namespace App\Actions\GradeScales;

use App\Actions\GradeScales\Concerns\InteractsWithGradeScaleActions;
use App\Actions\GradeScales\Concerns\ValidatesGradeScalePayload;
use App\Models\GradeScale;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Create a grade scale for the active school; the school's first scale becomes its default.
 *
 * @phpstan-import-type GradeScaleInput from ValidatesGradeScalePayload
 */
class CreateGradeScale
{
    use InteractsWithGradeScaleActions, ValidatesGradeScalePayload;

    /**
     * Authorize, lock the school row, validate, and create the scale with its bands.
     *
     * @param  GradeScaleInput  $input
     */
    public function handle(User $actor, array $input): GradeScale
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', GradeScale::class);

        try {
            $scale = $this->transactionWithBackoff(function () use ($actor, $school, $input): GradeScale {
                $this->lockSchool($school->id);
                $this->authorizeLockedActor($actor, $school->id, 'create', GradeScale::class);

                $validated = $this->validateGradeScalePayload($input, $school->id);

                return $this->createScaleWithBands($school->id, $validated['name'], $validated['bands'], $actor);
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $scale->refresh();
    }
}
