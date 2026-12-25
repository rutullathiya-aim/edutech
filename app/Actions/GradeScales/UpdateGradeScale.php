<?php

namespace App\Actions\GradeScales;

use App\Actions\GradeScales\Concerns\InteractsWithGradeScaleActions;
use App\Actions\GradeScales\Concerns\ValidatesGradeScalePayload;
use App\Models\GradeScale;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Rename a grade scale or change its grades.
 *
 * Grades are frozen while a final exam (locked, or in a closed year) uses the scale, so final results never change.
 *
 * @phpstan-import-type GradeScaleInput from ValidatesGradeScalePayload
 */
class UpdateGradeScale
{
    use InteractsWithGradeScaleActions, ValidatesGradeScalePayload;

    /**
     * Authorize, lock the school and scale rows, validate, and save the changed name and grades.
     *
     * @param  GradeScaleInput  $input
     *
     * @throws ValidationException
     */
    public function handle(User $actor, GradeScale $scale, array $input): GradeScale
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', GradeScale::class);

        if ($scale->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(GradeScale::class, [$scale->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $scale);

        try {
            $updatedScale = $this->transactionWithBackoff(function () use ($actor, $school, $scale, $input): GradeScale {
                $this->lockSchool($school->id);
                $lockedScale = $this->lockGradeScale($school->id, $scale->id);
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedScale);

                $this->ensureExpectedVersion($lockedScale, $input['expected_version'] ?? null);

                $validated = $this->validateGradeScalePayload($input, $school->id, $lockedScale->id);

                $oldBands = $this->bandsOf($lockedScale);
                $bandsChanged = $oldBands !== $validated['bands'];

                if ($bandsChanged && $lockedScale->isUsedByFinalExam()) {
                    throw ValidationException::withMessages([
                        'bands' => __('These grades are used by a locked exam or a closed year, so they cannot change. Add a new scale instead.'),
                    ]);
                }

                $lockedScale->name = $validated['name'];

                if ($lockedScale->isDirty('name')) {
                    $lockedScale->save();
                } elseif ($bandsChanged) {
                    $lockedScale->touch();
                }

                if ($bandsChanged) {
                    $this->replaceBands($lockedScale, $validated['bands']);
                    $this->logBandsChange($actor, $lockedScale, $oldBands, $validated['bands']);
                }

                return $lockedScale;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $updatedScale->refresh();
    }
}
