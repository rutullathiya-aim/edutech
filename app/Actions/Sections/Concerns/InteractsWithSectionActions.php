<?php

namespace App\Actions\Sections\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking, concurrency-version, and logging helpers for section actions.
 *
 * Lock order: school -> academic year -> section. Take the initial locks before the first plain read:
 * on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see, so
 * reading earlier would hide rows other transactions committed while this one waited for a lock.
 */
trait InteractsWithSectionActions
{
    use InteractsWithTenantActions;

    /**
     * Lock one of the school's academic years for update while serializing against year closing.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    protected function lockAcademicYearForSection(string $schoolId, string $academicYearId): AcademicYear
    {
        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($academicYearId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Attempt to lock a client-supplied academic year before validation runs, returning null if absent in this school.
     */
    protected function tryLockAcademicYearForSection(string $schoolId, string $academicYearId): ?AcademicYear
    {
        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($academicYearId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Lock one of the school's sections for update.
     *
     * @throws ModelNotFoundException<Section>
     */
    protected function lockSection(string $schoolId, string $sectionId): Section
    {
        return Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($sectionId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Reject stale UI saves or deletes when another session already modified this section.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedVersion(Section $lockedSection, mixed $expectedVersion): void
    {
        if ($expectedVersion === null || $expectedVersion === '') {
            return;
        }

        if (! is_string($expectedVersion) || ! hash_equals($lockedSection->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'section' => __('This section was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }

    /**
     * Run a callback with automatic activity logging suppressed on the given section while preserving prior state.
     *
     * @param  Closure(): void  $callback
     */
    protected function withoutModelLogging(Section $section, Closure $callback): void
    {
        $wasLoggingEnabled = $section->enableLoggingModelsEvents;
        $section->disableLogging();

        try {
            $callback();
        } finally {
            if ($wasLoggingEnabled) {
                $section->enableLogging();
            }
        }
    }
}
