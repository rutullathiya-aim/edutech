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
 * Shared locking, concurrency-version, date-bounds, overlap, and attendance-conflict helpers for holiday actions.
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
     * Require and verify the optimistic-concurrency version token so stale saves or deletes fail closed.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedVersion(Holiday $lockedHoliday, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'holiday' => __('A valid version token is required to update this holiday.'),
            ]);
        }

        if (! hash_equals($lockedHoliday->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'holiday' => __('This holiday was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }

    /**
     * Ensure both holiday start and end dates fall within the locked academic year's bounds.
     *
     * @throws ValidationException
     */
    protected function ensureRangeWithinAcademicYear(AcademicYear $lockedYear, string $startsOn, string $endsOn): void
    {
        $yearStart = $lockedYear->starts_on->startOfDay();
        $yearEnd = $lockedYear->ends_on->startOfDay();
        $holidayStart = CarbonImmutable::createFromFormat('!Y-m-d', $startsOn);
        $holidayEnd = CarbonImmutable::createFromFormat('!Y-m-d', $endsOn);

        $errors = [];

        if (! $holidayStart instanceof CarbonImmutable || $holidayStart->lessThan($yearStart) || $holidayStart->greaterThan($yearEnd)) {
            $errors['starts_on'] = __('Holiday dates must fall between :start and :end for :year.', [
                'start' => IndianDate::format($lockedYear->starts_on),
                'end' => IndianDate::format($lockedYear->ends_on),
                'year' => $lockedYear->name,
            ]);
        }

        if (! $holidayEnd instanceof CarbonImmutable || $holidayEnd->lessThan($yearStart) || $holidayEnd->greaterThan($yearEnd)) {
            $errors['ends_on'] = __('Holiday end date must fall between :start and :end for :year.', [
                'start' => IndianDate::format($lockedYear->starts_on),
                'end' => IndianDate::format($lockedYear->ends_on),
                'year' => $lockedYear->name,
            ]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Reject a holiday range if it overlaps another declared holiday or includes any recorded attendance session.
     *
     * @throws ValidationException
     */
    protected function ensureHolidayRangeAvailable(
        string $schoolId,
        string $startsOn,
        string $endsOn,
        ?string $ignoreHolidayId = null,
    ): void {
        $overlappingHoliday = Holiday::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->overlappingRange($startsOn, $endsOn)
            ->when(
                $ignoreHolidayId !== null,
                static fn ($query) => $query->whereKeyNot($ignoreHolidayId),
            )
            ->orderBy('starts_on')
            ->lockForUpdate()
            ->first(['id', 'starts_on', 'ends_on', 'name']);

        if ($overlappingHoliday instanceof Holiday) {
            throw ValidationException::withMessages([
                'starts_on' => __('These dates overlap an existing holiday (:name).', [
                    'name' => $overlappingHoliday->name,
                ]),
            ]);
        }

        /** @var CarbonImmutable|string|null $attendanceDate */
        $attendanceDate = AttendanceSession::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('date', '>=', $startsOn)
            ->where('date', '<=', $endsOn)
            ->orderBy('date')
            ->lockForUpdate()
            ->value('date');

        if ($attendanceDate !== null) {
            $parsedAttendanceDate = $attendanceDate instanceof CarbonImmutable
                ? $attendanceDate
                : CarbonImmutable::parse((string) $attendanceDate);

            throw ValidationException::withMessages([
                'starts_on' => __('Cannot mark :date with recorded attendance as a holiday. Delete those attendance sessions first, or skip this date.', [
                    'date' => IndianDate::format($parsedAttendanceDate),
                ]),
            ]);
        }
    }
}
