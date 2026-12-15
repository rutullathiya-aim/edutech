<?php

namespace App\Actions\Holidays\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\Scopes\SchoolScope;
use App\Support\IndianDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking, concurrency-version, date-bounds, and attendance-conflict helpers for holiday actions.
 *
 * Lock order: school -> academic year -> holiday. Take the initial locks before the first plain read:
 * on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see, so
 * reading earlier would hide rows other transactions committed while this one waited for a lock.
 */
trait InteractsWithHolidayActions
{
    use InteractsWithTenantActions;

    /**
     * Lock one of the school's academic years for update while serializing against year closing.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    protected function lockAcademicYearForHoliday(string $schoolId, string $academicYearId): AcademicYear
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
    protected function tryLockAcademicYearForHoliday(string $schoolId, string $academicYearId): ?AcademicYear
    {
        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($academicYearId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Lock one of the school's holidays for update.
     *
     * @throws ModelNotFoundException<Holiday>
     */
    protected function lockHoliday(string $schoolId, string $holidayId): Holiday
    {
        return Holiday::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($holidayId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Reject stale UI saves or deletes when another session already modified this holiday.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedVersion(Holiday $lockedHoliday, mixed $expectedVersion): void
    {
        if ($expectedVersion === null || $expectedVersion === '') {
            return;
        }

        if (! is_string($expectedVersion) || ! hash_equals($lockedHoliday->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'holiday' => __('This holiday was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }

    /**
     * Ensure the normalized Y-m-d holiday date falls within the locked academic year's bounds.
     *
     * @throws ValidationException
     */
    protected function ensureDateWithinAcademicYear(AcademicYear $lockedYear, string $dateString): void
    {
        $holidayDate = CarbonImmutable::createFromFormat('!Y-m-d', $dateString);

        if (
            ! $holidayDate instanceof CarbonImmutable
            || $holidayDate->lessThan($lockedYear->starts_on->startOfDay())
            || $holidayDate->greaterThan($lockedYear->ends_on->startOfDay())
        ) {
            throw ValidationException::withMessages([
                'date' => __('Holiday date must fall between :start and :end for :year.', [
                    'start' => IndianDate::format($lockedYear->starts_on),
                    'end' => IndianDate::format($lockedYear->ends_on),
                    'year' => $lockedYear->name,
                ]),
            ]);
        }
    }

    /**
     * Reject a holiday date if another holiday or any attendance session already exists on that date.
     *
     * @throws ValidationException
     */
    protected function ensureHolidayDateAvailable(string $schoolId, string $dateString, ?string $ignoreHolidayId = null): void
    {
        $duplicateExists = Holiday::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('date', $dateString)
            ->when(
                $ignoreHolidayId !== null,
                static fn ($query) => $query->whereKeyNot($ignoreHolidayId),
            )
            ->lockForUpdate()
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'date' => __('A holiday is already recorded for this date.'),
            ]);
        }

        $attendanceExists = AttendanceSession::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('date', $dateString)
            ->lockForUpdate()
            ->exists();

        if ($attendanceExists) {
            throw ValidationException::withMessages([
                'date' => __('Cannot mark a date with recorded attendance as a holiday. Delete those attendance sessions first, or skip this date.'),
            ]);
        }
    }
}
