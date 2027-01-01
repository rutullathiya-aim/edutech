<?php

namespace App\Actions\GradeScales;

use App\Actions\GradeScales\Concerns\InteractsWithGradeScaleActions;
use App\Models\GradeScale;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Make a grade scale the school's default, the scale new exam classes start with.
 */
class MakeGradeScaleDefault
{
    use InteractsWithGradeScaleActions;

    /**
     * Authorize, lock the school and both scale rows, and move the default flag to the given scale.
     */
    public function handle(User $actor, GradeScale $scale): GradeScale
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', GradeScale::class);

        if ($scale->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(GradeScale::class, [$scale->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $scale);

        return $this->transactionWithBackoff(function () use ($actor, $school, $scale): GradeScale {
            $this->lockSchool($school->id);
            $lockedScale = $this->lockGradeScale($school->id, $scale->id);
            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedScale);

            if ($lockedScale->is_default) {
                return $lockedScale;
            }

            $previousDefaults = GradeScale::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('is_default', true)
                ->lockForUpdate()
                ->get();

            foreach ($previousDefaults as $previousDefault) {
                $previousDefault->is_default = false;
                $previousDefault->save();
            }

            $lockedScale->is_default = true;
            $lockedScale->save();

            return $lockedScale;
        });
    }
}
