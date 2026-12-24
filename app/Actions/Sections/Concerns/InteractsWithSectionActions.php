<?php

namespace App\Actions\Sections\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Enums\SchoolRole;
use App\Models\AcademicYear;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking, concurrency-version, and logging helpers for section actions.
 *
 * Canonical lock order: school -> academic year -> section -> membership(s) sorted by id ASC.
 * Take the initial locks before the first plain read: on MySQL the first plain read in a
 * transaction fixes the snapshot that later plain reads see, so reading earlier would hide
 * rows other transactions committed while this one waited for a lock.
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
     * Require and verify the optimistic-concurrency version token so stale saves or deletes fail closed.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedVersion(Section $lockedSection, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                'section' => __('A valid version token is required to update this section.'),
            ]);
        }

        if (! hash_equals($lockedSection->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'section' => __('This section was updated in another session. Reopen the modal and try again.'),
            ]);
        }
    }

    /**
     * Verify that a candidate class teacher holds an effectively active staff membership in the current school.
     *
     * When a pre-locked membership is supplied (from sorted `id ASC` locking), checks that exact row
     * without issuing another `lockForUpdate()` that could invert lock order.
     *
     * @throws ValidationException
     */
    protected function ensureActiveClassTeacherMembership(
        string $schoolId,
        string $teacherUserId,
        ?Membership $prelockedMembership = null,
        bool $membershipPrechecked = false,
    ): void {
        if ($membershipPrechecked && ! $prelockedMembership instanceof Membership) {
            throw ValidationException::withMessages([
                'class_teacher_user_id' => __('The selected user must have an active staff membership in this school.'),
            ]);
        }

        $query = Membership::query()
            ->where('school_id', $schoolId)
            ->effectivelyActiveStaff()
            ->withSchoolRole(SchoolRole::staffCases(), $schoolId);

        if ($prelockedMembership instanceof Membership) {
            $query->whereKey($prelockedMembership->id);
        } else {
            $query->where('user_id', $teacherUserId)->lockForUpdate();
        }

        if (! $query->exists()) {
            throw ValidationException::withMessages([
                'class_teacher_user_id' => __('The selected user must have an active staff membership in this school.'),
            ]);
        }
    }

    /**
     * Record a domain-level activity log entry when a section's class teacher is assigned, reassigned, or cleared.
     */
    protected function logClassTeacherChange(User $actor, Section $section, ?string $oldTeacherId, ?string $newTeacherId): void
    {
        activity('section')
            ->causedBy($actor)
            ->performedOn($section)
            ->event('class_teacher_assigned')
            ->withProperties([
                'section_id' => $section->id,
                'academic_year_id' => $section->academic_year_id,
                'old_class_teacher_user_id' => $oldTeacherId,
                'new_class_teacher_user_id' => $newTeacherId,
            ])
            ->log($newTeacherId !== null
                ? "Assigned class teacher for section {$section->name}"
                : "Unassigned class teacher for section {$section->name}");
    }
}
