<?php

namespace App\Actions\Sections\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Enums\SchoolRole;
use App\Models\AcademicYear;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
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
    use InteractsWithTenantActions, LogsClassTeacherChanges;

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
     * Refuse a teacher who is already class teacher of another section in the same academic year.
     *
     * Callers lock the teacher's membership first, so two saves for the same teacher run one after the other.
     *
     * @throws ValidationException
     */
    protected function ensureTeacherHasNoOtherSection(
        string $schoolId,
        string $academicYearId,
        string $teacherUserId,
        ?string $exceptSectionId = null,
    ): void {
        $takenSectionLabel = Section::classTeacherSectionLabels($schoolId, $academicYearId, $exceptSectionId, [$teacherUserId])[$teacherUserId] ?? null;

        if ($takenSectionLabel !== null) {
            throw ValidationException::withMessages([
                'class_teacher_user_id' => __('This teacher is already class teacher of :section.', ['section' => $takenSectionLabel]),
            ]);
        }
    }

    /**
     * Turn a unique index violation into the validation error for the field it guards.
     */
    protected function translateUniqueConstraintViolation(UniqueConstraintViolationException $exception): ValidationException
    {
        if (str_contains($exception->getMessage(), 'sections_class_teacher_unique')) {
            return ValidationException::withMessages([
                'class_teacher_user_id' => __('This teacher is already class teacher of another section in this academic year.'),
            ]);
        }

        return ValidationException::withMessages([
            'name' => __('A section with this name already exists for the selected class and academic year.'),
        ]);
    }

    /**
     * Pick the well-formed, distinct teacher user IDs from raw input so their memberships can be locked before validation.
     *
     * @param  list<mixed>  $rawTeacherUserIds
     * @return list<string>
     */
    protected function prelockableTeacherUserIds(array $rawTeacherUserIds): array
    {
        $userIds = [];

        foreach ($rawTeacherUserIds as $rawTeacherUserId) {
            $trimmed = is_string($rawTeacherUserId) ? trim($rawTeacherUserId) : '';

            if (Str::isUlid($trimmed)) {
                $userIds[$trimmed] = $trimmed;
            }
        }

        return array_values($userIds);
    }
}
