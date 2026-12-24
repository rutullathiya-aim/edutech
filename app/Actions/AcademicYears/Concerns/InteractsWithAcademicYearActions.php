<?php

namespace App\Actions\AcademicYears\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking, constraint-translation, and current-year transition helpers for academic year actions.
 *
 * Canonical lock order: school -> academic year(s) -> membership. Take the initial school (and target/current year)
 * locks before the first plain read: on MySQL the first plain read in a transaction fixes the snapshot that
 * later plain reads see, so reading earlier would hide rows other transactions committed while this one waited
 * for a lock.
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
     * Lock the school's existing current academic year row (if any) before locking actor membership.
     */
    protected function lockCurrentAcademicYear(string $schoolId, ?string $excludeId = null): ?AcademicYear
    {
        $query = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('current_flag', 1);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->lockForUpdate()->first();
    }

    /**
     * Demote the school's existing current academic year before promoting or inserting another year.
     */
    protected function demotePreviousCurrentYear(AcademicYear $targetYear, ?AcademicYear $prelockedCurrent = null): ?AcademicYear
    {
        $previousCurrent = $prelockedCurrent ?? $this->lockCurrentAcademicYear(
            $targetYear->school_id,
            $targetYear->getKey() !== null ? (string) $targetYear->getKey() : null,
        );

        if (
            $previousCurrent instanceof AcademicYear
            && ($targetYear->getKey() === null || $previousCurrent->id !== $targetYear->getKey())
            && $previousCurrent->is_current
        ) {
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
     * Translate database unique-key conflicts into user-facing validation errors.
     */
    protected function translateUniqueConstraintViolation(UniqueConstraintViolationException $exception): ValidationException
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'ay_school_current_unique')) {
            return ValidationException::withMessages([
                'status' => __('Another academic year is already marked as current. Refresh and try again.'),
            ]);
        }

        return ValidationException::withMessages([
            'name' => __('An academic year with this name already exists for this school.'),
        ]);
    }
}
