<?php

namespace App\Actions\TeachingAssignments;

use App\Concerns\InteractsWithTenantActions;
use App\Enums\SchoolRole;
use App\Models\AcademicYear;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Save who teaches each subject to one section, adding, changing, and removing teachers in one transaction.
 */
class SaveSectionTeachers
{
    use InteractsWithTenantActions;

    public const string CLOSED_YEAR_MESSAGE = 'Subject teachers cannot be changed in a closed academic year.';

    public const string STALE_VERSION_MESSAGE = 'The subject teachers for this section were changed in another session. Reopen it and try again.';

    /**
     * The most subjects one save may touch; a school's subject list is far shorter.
     */
    private const int MAX_SUBJECTS = 200;

    /**
     * Authorize, lock, and apply the requested teachers, logging each added, changed, or removed teacher.
     *
     * @param  mixed  $teacherIdsBySubject  Map of subject ID to teacher user ID, or to an empty value to remove the
     *                                      subject's teacher. Subjects left out of the map keep their teacher.
     * @return Collection<int, TeachingAssignment> The section's subject teachers after the save.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, Section $section, mixed $teacherIdsBySubject, mixed $expectedVersion): Collection
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', TeachingAssignment::class);

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'manageSection', [TeachingAssignment::class, $section]);

        $requestedTeachers = $this->normalizeRequestedTeachers($teacherIdsBySubject);

        return $this->transactionWithBackoff(function () use ($actor, $school, $section, $requestedTeachers, $expectedVersion): Collection {
            // Canonical lock order: school -> academic_year -> section -> membership(s) sorted by id ASC.
            $this->lockSchool($school->id);

            $academicYear = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($section->academic_year_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSection = Section::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereKey($section->id)
                ->lockForUpdate()
                ->firstOrFail();

            $requestedTeacherIds = array_values(array_unique(array_filter($requestedTeachers)));
            $lockedMemberships = $this->lockActorAndManyTargetMemberships($actor, $school->id, $requestedTeacherIds);
            $this->authorizeForSchool($actor, $school->id, 'manageSection', [TeachingAssignment::class, $lockedSection]);

            if ($academicYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                ]);
            }

            $currentAssignments = TeachingAssignment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('section_id', $lockedSection->id)
                ->get()
                ->keyBy('subject_id');

            if (! is_string($expectedVersion) || ! hash_equals(TeachingAssignment::versionTokenFor($currentAssignments), $expectedVersion)) {
                throw ValidationException::withMessages([
                    'section' => __(self::STALE_VERSION_MESSAGE),
                ]);
            }

            $subjects = Subject::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->whereIn('id', array_keys($requestedTeachers))
                ->get(['id', 'school_id', 'name', 'status'])
                ->keyBy('id');

            $eligibleTeacherIds = [];

            if ($lockedMemberships['targets']->isNotEmpty()) {
                $eligibleMemberships = Membership::query()
                    ->where('school_id', $school->id)
                    ->whereKey($lockedMemberships['targets']->pluck('id')->all())
                    ->effectivelyActiveStaff()
                    ->withSchoolRole(SchoolRole::staffCases(), $school->id)
                    ->get(['id', 'user_id']);

                foreach ($eligibleMemberships as $eligibleMembership) {
                    $eligibleTeacherIds[] = $eligibleMembership->user_id;
                }
            }

            $this->ensureRequestIsValid($requestedTeachers, $currentAssignments, $subjects, $eligibleTeacherIds);

            foreach ($requestedTeachers as $subjectId => $teacherId) {
                $existingAssignment = $currentAssignments->get($subjectId);

                if ($teacherId === null) {
                    $existingAssignment?->delete();

                    continue;
                }

                if ($existingAssignment instanceof TeachingAssignment) {
                    if ($existingAssignment->teacher_user_id !== $teacherId) {
                        $existingAssignment->teacher_user_id = $teacherId;
                        $existingAssignment->save();
                    }

                    continue;
                }

                $newAssignment = new TeachingAssignment([
                    'section_id' => $lockedSection->id,
                    'subject_id' => $subjectId,
                    'teacher_user_id' => $teacherId,
                ]);
                $newAssignment->school_id = $school->id;
                $newAssignment->save();
            }

            return TeachingAssignment::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('section_id', $lockedSection->id)
                ->get();
        });
    }

    /**
     * Turn the untrusted request into a map of subject ID to teacher user ID or null, rejecting any malformed entry.
     *
     * @return array<string, string|null>
     *
     * @throws ValidationException
     */
    private function normalizeRequestedTeachers(mixed $teacherIdsBySubject): array
    {
        if (! is_array($teacherIdsBySubject) || count($teacherIdsBySubject) > self::MAX_SUBJECTS) {
            throw ValidationException::withMessages([
                'teachers' => __('The subject teachers could not be read. Reopen the section and try again.'),
            ]);
        }

        $normalized = [];

        foreach ($teacherIdsBySubject as $subjectId => $teacherId) {
            $trimmedSubjectId = is_string($subjectId) ? trim($subjectId) : '';
            $trimmedTeacherId = is_string($teacherId) ? trim($teacherId) : $teacherId;

            if (! Str::isUlid($trimmedSubjectId)) {
                throw ValidationException::withMessages([
                    'teachers' => __('The subject teachers could not be read. Reopen the section and try again.'),
                ]);
            }

            if ($trimmedTeacherId === null || $trimmedTeacherId === '') {
                $normalized[$trimmedSubjectId] = null;

                continue;
            }

            if (! is_string($trimmedTeacherId) || ! Str::isUlid($trimmedTeacherId)) {
                throw ValidationException::withMessages([
                    "teachers.{$trimmedSubjectId}" => __('Select a teacher from the list.'),
                ]);
            }

            $normalized[$trimmedSubjectId] = $trimmedTeacherId;
        }

        return $normalized;
    }

    /**
     * Check every requested change against the locked subjects and staff before anything is written.
     *
     * A row left as it was is always accepted, so a teacher who has since been disabled can stay listed until replaced.
     *
     * @param  array<string, string|null>  $requestedTeachers
     * @param  Collection<string, TeachingAssignment>  $currentAssignments
     * @param  Collection<string, Subject>  $subjects
     * @param  list<string>  $eligibleTeacherIds
     *
     * @throws ValidationException
     */
    private function ensureRequestIsValid(
        array $requestedTeachers,
        Collection $currentAssignments,
        Collection $subjects,
        array $eligibleTeacherIds,
    ): void {
        $errors = [];

        foreach ($requestedTeachers as $subjectId => $teacherId) {
            $subject = $subjects->get($subjectId);

            if (! $subject instanceof Subject) {
                $errors["teachers.{$subjectId}"] = __('This subject no longer exists.');

                continue;
            }

            if ($teacherId === null || $currentAssignments->get($subjectId)?->teacher_user_id === $teacherId) {
                continue;
            }

            if ($subject->isInactive()) {
                $errors["teachers.{$subjectId}"] = __(':subject is inactive, so its teacher can only be removed.', ['subject' => $subject->name]);

                continue;
            }

            if (! in_array($teacherId, $eligibleTeacherIds, true)) {
                $errors["teachers.{$subjectId}"] = __('The selected teacher must be an active staff member of this school.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
