<?php

namespace App\Actions\AcademicYears\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Shared locking and current-year transition helpers for academic year actions.
 *
 * Lock order: school -> academic year(s). Take the initial school (and target year) locks before the first
 * plain read: on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see,
 * so reading earlier would hide rows other transactions committed while this one waited for a lock. Later
 * locking reads (such as `demotePreviousCurrentYear()` demoting the previous current row) after plain
 * reads remain safe because locking reads always inspect the latest committed rows.
 */
trait InteractsWithAcademicYearActions
{
    use InteractsWithTenantActions;

    /**
     * Lock one of the school's academic years for update.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    protected function lockAcademicYear(string $schoolId, string $academicYearId): AcademicYear
    {
        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($academicYearId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock and demote the current school's existing active academic year before promoting or inserting another year.
     */
    protected function demotePreviousCurrentYear(AcademicYear $targetYear): ?AcademicYear
    {
        $query = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $targetYear->school_id)
            ->where('current_flag', 1);

        if ($targetYear->getKey() !== null) {
            $query->where('id', '!=', $targetYear->getKey());
        }

        $previousCurrent = $query->lockForUpdate()->first();

        if ($previousCurrent instanceof AcademicYear) {
            $this->withoutModelLogging($previousCurrent, static function () use ($previousCurrent): void {
                $previousCurrent->is_current = false;
                $previousCurrent->save();
            });
        }

        return $previousCurrent;
    }

    /**
     * Write the domain activity log entry when an academic year becomes the school's current year.
     */
    protected function recordMarkedCurrentActivity(
        User $actor,
        AcademicYear $academicYear,
        ?AcademicYear $previousCurrent = null,
    ): void {
        activity('academic_year')
            ->causedBy($actor)
            ->performedOn($academicYear)
            ->event('academic_year_marked_current')
            ->withProperties([
                'previous_academic_year_id' => $previousCurrent?->id,
                'previous_academic_year_name' => $previousCurrent?->name,
            ])
            ->log('Academic year marked as current');
    }

    /**
     * Run a callback with automatic activity logging suppressed on the given model while preserving prior state.
     *
     * @param  Closure(): void  $callback
     */
    protected function withoutModelLogging(AcademicYear $academicYear, Closure $callback): void
    {
        $wasLoggingEnabled = $academicYear->enableLoggingModelsEvents;
        $academicYear->disableLogging();

        try {
            $callback();
        } finally {
            if ($wasLoggingEnabled) {
                $academicYear->enableLogging();
            }
        }
    }
}
