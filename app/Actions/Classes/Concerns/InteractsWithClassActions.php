<?php

namespace App\Actions\Classes\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Shared locking and logging helpers for school class actions.
 *
 * Lock order: school -> class(es). Take the initial school (and target class) locks before the first
 * plain read: on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see,
 * so reading earlier would hide rows other transactions committed while this one waited for a lock. Later
 * locking reads (such as `ReorderSchoolClasses` or `nextSortOrder()` locking rows) after plain reads remain
 * safe because locking reads always inspect the latest committed rows.
 */
trait InteractsWithClassActions
{
    use InteractsWithTenantActions;

    /**
     * Lock one of the school's classes for update.
     *
     * @throws ModelNotFoundException<SchoolClass>
     */
    protected function lockSchoolClass(string $schoolId, string $classId): SchoolClass
    {
        return SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($classId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Run a callback with automatic activity logging suppressed on the given class while preserving prior state.
     *
     * @param  Closure(): void  $callback
     */
    protected function withoutModelLogging(SchoolClass $schoolClass, Closure $callback): void
    {
        $wasLoggingEnabled = $schoolClass->enableLoggingModelsEvents;
        $schoolClass->disableLogging();

        try {
            $callback();
        } finally {
            if ($wasLoggingEnabled) {
                $schoolClass->enableLogging();
            }
        }
    }
}
