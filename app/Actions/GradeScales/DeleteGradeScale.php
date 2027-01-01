<?php

namespace App\Actions\GradeScales;

use App\Actions\GradeScales\Concerns\InteractsWithGradeScaleActions;
use App\Models\ExamClass;
use App\Models\GradeScale;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Delete a grade scale that is neither the school's default nor used by any exam.
 */
class DeleteGradeScale
{
    use InteractsWithGradeScaleActions;

    /**
     * Authorize, lock the school and scale rows, check the scale is unused, and delete it with its bands.
     *
     * @throws ValidationException
     */
    public function handle(User $actor, GradeScale $scale, mixed $expectedVersion): void
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', GradeScale::class);

        if ($scale->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(GradeScale::class, [$scale->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'delete', $scale);

        $this->transactionWithBackoff(function () use ($actor, $school, $scale, $expectedVersion): void {
            $this->lockSchool($school->id);
            $lockedScale = $this->lockGradeScale($school->id, $scale->id);
            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedScale);

            $this->ensureExpectedVersion($lockedScale, $expectedVersion);

            if ($lockedScale->is_default) {
                throw ValidationException::withMessages([
                    'scale' => __('The default scale cannot be deleted. Make another scale the default first.'),
                ]);
            }

            $isUsed = ExamClass::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('grade_scale_id', $lockedScale->id)
                ->exists();

            if ($isUsed) {
                throw ValidationException::withMessages([
                    'scale' => __('This scale is used by an exam, so it cannot be deleted.'),
                ]);
            }

            $lockedScale->delete();
        });
    }
}
