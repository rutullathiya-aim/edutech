<?php

namespace App\Actions\AcademicYears\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/**
 * Shared locking and current-year transition helpers for academic year actions.
 *
 * Lock order: school -> academic year(s). Take the initial school (and target year) locks before the first
 * plain read: on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see,
 * so reading earlier would hide rows other transactions committed while this one waited for a lock. Later
 * locking reads (such as `applyCurrentAcademicYear()` demoting the previous current row) after plain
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
     * Atomically switch the school's active year onto the locked target and write its audit entry.
     *
     * Queries the unique `(school_id, current_flag)` index so MySQL locks only the active row
     * instead of scanning and locking all academic year rows for the school.
     *
     * The caller's `lockSchool()` serializes concurrent current-year transitions per school to prevent
     * A→B / B→A deadlocks; this method then locks and demotes the existing active row before promotion.
     */
    protected function applyCurrentAcademicYear(User $actor, AcademicYear $lockedYear): void
    {
        if ($lockedYear->isClosed()) {
            throw new LogicException('A closed academic year cannot be marked as current.');
        }

        if ($lockedYear->is_current) {
            return;
        }

        $previousCurrent = $this->demotePreviousCurrentYear($lockedYear);

        $this->withoutModelLogging($lockedYear, static function () use ($lockedYear): void {
            $lockedYear->is_current = true;
            $lockedYear->save();
        });

        activity('academic_year')
            ->causedBy($actor)
            ->performedOn($lockedYear)
            ->event('academic_year_marked_current')
            ->withProperties([
                'previous_academic_year_id' => $previousCurrent?->id,
                'previous_academic_year_name' => $previousCurrent?->name,
            ])
            ->log('Academic year marked as current');
    }

    /**
     * Lock and demote the current school's existing active academic year before promoting another year.
     */
    protected function demotePreviousCurrentYear(AcademicYear $lockedYear): ?AcademicYear
    {
        $previousCurrent = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $lockedYear->school_id)
            ->where('current_flag', 1)
            ->where('id', '!=', $lockedYear->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if ($previousCurrent instanceof AcademicYear) {
            $this->withoutModelLogging($previousCurrent, static function () use ($previousCurrent): void {
                $previousCurrent->is_current = false;
                $previousCurrent->save();
            });
        }

        return $previousCurrent;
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
