<?php

namespace App\Actions\Attendance;

use App\Actions\Sections\Concerns\InteractsWithSectionActions;
use App\Enums\SchoolRole;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class AssignClassTeacher
{
    use InteractsWithSectionActions;

    /**
     * Assign or unassign a class teacher for a section inside the current school and log the change.
     *
     * A teacher who is already class teacher of another section in the same academic year is refused.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Section|AcademicYear|School>
     * @throws ValidationException
     */
    public function handle(User $actor, Section $section, ?User $teacher, mixed $expectedVersion = null): Section
    {
        $school = CurrentSchool::getOrFail();

        // Enforce class-level attendance.manage (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'assignClassTeacher', Section::class);

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'assignClassTeacher', $section);

        try {
            return $this->assignInTransaction($actor, $school->id, $section, $teacher, $expectedVersion);
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }
    }

    /**
     * Lock the school, year, section, and memberships, then apply the assignment.
     */
    private function assignInTransaction(User $actor, string $schoolId, Section $section, ?User $teacher, mixed $expectedVersion): Section
    {
        return $this->transactionWithBackoff(function () use ($actor, $schoolId, $section, $teacher, $expectedVersion): Section {
            // Canonical lock order: school -> academic_year -> section -> membership(s) sorted by id ASC.
            $this->lockSchool($schoolId);

            $academicYear = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->whereKey($section->academic_year_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSection = Section::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->whereKey($section->id)
                ->lockForUpdate()
                ->firstOrFail();

            $targetUserId = $teacher instanceof User ? $teacher->id : null;
            $lockedMemberships = $this->lockActorAndTargetMemberships($actor, $schoolId, $targetUserId);
            $this->authorizeForSchool($actor, $schoolId, 'assignClassTeacher', $lockedSection);

            if ($academicYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __('Cannot assign a class teacher in a closed academic year.'),
                ]);
            }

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

            $newTeacherId = null;

            if ($teacher instanceof User) {
                $targetMembership = $lockedMemberships['target'];

                $isEligibleStaff = $targetMembership instanceof Membership
                    && Membership::query()
                        ->whereKey($targetMembership->id)
                        ->where('school_id', $schoolId)
                        ->effectivelyActiveStaff()
                        ->withSchoolRole(SchoolRole::staffCases(), $schoolId)
                        ->exists();

                if (! $isEligibleStaff) {
                    throw ValidationException::withMessages([
                        'class_teacher_user_id' => __('The selected user must have an active staff membership in this school.'),
                    ]);
                }

                $this->ensureTeacherHasNoOtherSection($schoolId, $lockedSection->academic_year_id, $teacher->id, $lockedSection->id);

                $newTeacherId = $teacher->id;
            }

            $oldTeacherId = $lockedSection->class_teacher_user_id;

            if ($oldTeacherId === $newTeacherId) {
                return $lockedSection->load('classTeacher');
            }

            $lockedSection->class_teacher_user_id = $newTeacherId;
            $lockedSection->save();

            activity('section')
                ->causedBy($actor)
                ->performedOn($lockedSection)
                ->event('class_teacher_assigned')
                ->withProperties([
                    'section_id' => $lockedSection->id,
                    'academic_year_id' => $lockedSection->academic_year_id,
                    'old_class_teacher_user_id' => $oldTeacherId,
                    'new_class_teacher_user_id' => $newTeacherId,
                ])
                ->log($newTeacherId !== null
                    ? "Assigned class teacher for section {$lockedSection->name}"
                    : "Unassigned class teacher for section {$lockedSection->name}");

            return $lockedSection->refresh()->load('classTeacher');
        });
    }
}
