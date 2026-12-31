<?php

namespace App\Actions\GradeScales\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\GradeScale;
use App\Models\GradeScaleBand;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking, versioning, band storage, and logging helpers for grade scale actions.
 *
 * Lock order: school -> grade scale(s). The school lock serializes the per-school name and default rules.
 *
 * @phpstan-import-type ValidatedBand from ValidatesGradeScalePayload
 */
trait InteractsWithGradeScaleActions
{
    use InteractsWithTenantActions;

    /**
     * Lock one of the school's grade scales for update, with its bands loaded.
     *
     * @throws ModelNotFoundException<GradeScale>
     */
    protected function lockGradeScale(string $schoolId, string $scaleId): GradeScale
    {
        return GradeScale::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($scaleId)
            ->lockForUpdate()
            ->with(['bands' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class)])
            ->firstOrFail();
    }

    /**
     * Reject a stale save or delete when another session already changed the scale.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedVersion(GradeScale $lockedScale, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || ! hash_equals($lockedScale->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'scale' => __('This grade scale was changed in another session. Reopen it and try again.'),
            ]);
        }
    }

    /**
     * Create a scale with its bands, making it the default when the school has no default yet, and log it once.
     *
     * @param  list<ValidatedBand>  $bands
     */
    protected function createScaleWithBands(string $schoolId, string $name, array $bands, ?User $actor): GradeScale
    {
        $hasDefault = GradeScale::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('is_default', true)
            ->exists();

        $scale = new GradeScale(['name' => $name]);
        $scale->school_id = $schoolId;
        $scale->is_default = ! $hasDefault;

        $this->withoutModelLogging($scale, static function () use ($scale): void {
            $scale->save();
        });

        $this->replaceBands($scale, $bands);

        $logger = activity('grade_scale')
            ->performedOn($scale)
            ->event('created')
            ->withProperties([
                'attributes' => ['name' => $scale->name, 'is_default' => $scale->is_default],
                'bands' => $bands,
            ]);

        if ($actor instanceof User) {
            $logger->causedBy($actor);
        }

        $logger->log('created');

        return $scale;
    }

    /**
     * Replace all of a scale's bands with the given ones.
     *
     * @param  list<ValidatedBand>  $bands
     */
    protected function replaceBands(GradeScale $scale, array $bands): void
    {
        GradeScaleBand::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $scale->school_id)
            ->where('grade_scale_id', $scale->id)
            ->delete();

        foreach ($bands as $band) {
            $gradeScaleBand = new GradeScaleBand([
                'grade_scale_id' => $scale->id,
                'grade' => $band['grade'],
                'min_percent' => $band['min_percent'],
            ]);
            $gradeScaleBand->school_id = $scale->school_id;
            $gradeScaleBand->save();
        }

        $scale->unsetRelation('bands');
    }

    /**
     * Record the scale's grades before and after a change in the activity log.
     *
     * @param  list<ValidatedBand>  $oldBands
     * @param  list<ValidatedBand>  $newBands
     */
    protected function logBandsChange(?User $actor, GradeScale $scale, array $oldBands, array $newBands): void
    {
        $logger = activity('grade_scale')
            ->performedOn($scale)
            ->event('grade_scale_bands_changed')
            ->withProperties([
                'old_bands' => $oldBands,
                'new_bands' => $newBands,
            ]);

        if ($actor instanceof User) {
            $logger->causedBy($actor);
        }

        $logger->log("Grades changed for grade scale {$scale->name}");
    }

    /**
     * Get the loaded bands of a scale in the stored shape used for comparison and logging.
     *
     * @return list<ValidatedBand>
     */
    protected function bandsOf(GradeScale $scale): array
    {
        $bands = [];

        foreach ($scale->bands as $band) {
            $bands[] = ['grade' => $band->grade, 'min_percent' => $band->min_percent];
        }

        return $bands;
    }

    /**
     * Translate database unique-key conflicts into user-facing validation errors.
     */
    protected function translateUniqueConstraintViolation(UniqueConstraintViolationException $exception): ValidationException
    {
        if (str_contains($exception->getMessage(), 'gs_school_default_unique')) {
            return ValidationException::withMessages([
                'scale' => __('Another grade scale became the default at the same time. Reload and try again.'),
            ]);
        }

        return ValidationException::withMessages([
            'name' => __('Another grade scale already has this name.'),
        ]);
    }
}
