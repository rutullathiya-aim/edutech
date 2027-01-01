<?php

namespace App\Actions\Sections;

use App\Actions\Sections\Concerns\InteractsWithSectionActions;
use App\Actions\Sections\Concerns\ValidatesSectionPayload;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Update an existing class section within an open academic year of the active school.
 *
 * @phpstan-import-type SectionInput from ValidatesSectionPayload
 */
class UpdateSection
{
    use InteractsWithSectionActions, ValidatesSectionPayload;

    /**
     * Message shown when attempting to change class or name on a section that already has enrollments or attendance.
     */
    public const string LINKED_IDENTITY_LOCKED_MESSAGE = 'Class and section name cannot be changed once enrollments or attendance records exist.';

    /**
     * Message shown when attempting to edit a section belonging to a closed academic year.
     */
    public const string CLOSED_YEAR_MESSAGE = 'Sections in a closed academic year cannot be edited.';

    /**
     * Authorize, lock school/year/section rows, enforce concurrency and linked-data locks, and update the section.
     *
     * @param  SectionInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|AcademicYear|Section>
     * @throws ValidationException
     */
    public function handle(User $actor, Section $section, array $input): Section
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Section::class);

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $section);

        $prelockTeacherUserId = $this->prelockableTeacherUserIds([$input['class_teacher_user_id'] ?? null])[0] ?? null;

        try {
            /** @var array{section: Section, saved: bool} $result */
            $result = $this->transactionWithBackoff(function () use ($actor, $school, $section, $input, $prelockTeacherUserId): array {
                // Canonical lock order: school -> academic_year -> section -> membership(s) sorted by id ASC.
                $this->lockSchool($school->id);
                $lockedYear = $this->lockAcademicYearForSection($school->id, $section->academic_year_id);
                $lockedSection = $this->lockSection($school->id, $section->id);
                $prelockedTeacherUserIds = $this->prelockableTeacherUserIds([
                    $prelockTeacherUserId !== $lockedSection->class_teacher_user_id ? $prelockTeacherUserId : null,
                ]);
                $lockedMemberships = $this->lockActorAndManyTargetMemberships($actor, $school->id, $prelockedTeacherUserIds);
                $this->authorizeForSchool($actor, $school->id, 'update', $lockedSection);

                if ($lockedYear->isClosed()) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                    ]);
                }

                $this->ensureExpectedVersion($lockedSection, $input['expected_version'] ?? null);

                // Academic year stays immutable on update so existing enrollments cannot shift years.
                $updateInput = $input;
                $updateInput['academic_year_id'] = $lockedSection->academic_year_id;

                $normalized = $this->normalizeSectionInput(
                    $updateInput,
                    $lockedSection->academic_year_id,
                    $lockedSection->class_id,
                    $lockedSection->name,
                    defaultRoom: $lockedSection->room,
                    useDefaultRoom: true,
                    defaultClassTeacherUserId: $lockedSection->class_teacher_user_id,
                    useDefaultClassTeacherUserId: true,
                );

                $previousTeacherId = $lockedSection->class_teacher_user_id;
                $classChanged = array_key_exists('class_id', $input) && $normalized['class_id'] !== $lockedSection->class_id;
                $nameChanged = array_key_exists('name', $input) && $normalized['name'] !== $lockedSection->name;
                $teacherChanged = array_key_exists('class_teacher_user_id', $input) && $normalized['class_teacher_user_id'] !== $previousTeacherId;

                if ($teacherChanged) {
                    $this->authorizeForSchool($actor, $school->id, 'assignClassTeacher', $lockedSection);
                }

                if (($classChanged || $nameChanged) && $lockedSection->hasLinkedData()) {
                    $errors = [];

                    if ($classChanged) {
                        $errors['class_id'] = __(self::LINKED_IDENTITY_LOCKED_MESSAGE);
                    }

                    if ($nameChanged) {
                        $errors['name'] = __(self::LINKED_IDENTITY_LOCKED_MESSAGE);
                    }

                    throw ValidationException::withMessages($errors);
                }

                $validated = $this->validateNormalizedSectionPayload(
                    $normalized,
                    ignoreSectionId: $lockedSection->id,
                    schoolId: $school->id,
                    checkAcademicYear: false,
                    checkClass: $classChanged,
                    checkNameUniqueness: $classChanged || $nameChanged,
                    checkClassTeacher: $teacherChanged,
                );

                $teacherUserId = $validated['class_teacher_user_id'];

                if ($teacherChanged && $teacherUserId !== null) {
                    $this->ensureActiveClassTeacherMembership(
                        $school->id,
                        $teacherUserId,
                        $lockedMemberships['targets']->get($teacherUserId),
                        membershipPrechecked: in_array($teacherUserId, $prelockedTeacherUserIds, true),
                    );
                    $this->ensureTeacherHasNoOtherSection($school->id, $lockedSection->academic_year_id, $teacherUserId, $lockedSection->id);
                }

                $lockedSection->fill([
                    'class_id' => $validated['class_id'],
                    'name' => $validated['name'],
                    'room' => $validated['room'],
                ]);

                $fieldsDirty = $lockedSection->isDirty();

                if ($teacherChanged) {
                    $lockedSection->class_teacher_user_id = $validated['class_teacher_user_id'];
                }

                $wasSaved = false;

                if ($fieldsDirty) {
                    $lockedSection->save();
                    $wasSaved = true;
                } elseif ($teacherChanged) {
                    $this->withoutModelLogging($lockedSection, function () use ($lockedSection): void {
                        $lockedSection->save();
                    });
                    $wasSaved = true;
                }

                if ($teacherChanged) {
                    $this->logClassTeacherChange($actor, $lockedSection, $previousTeacherId, $validated['class_teacher_user_id']);
                }

                return ['section' => $lockedSection, 'saved' => $wasSaved];
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $result['saved'] ? $result['section']->refresh() : $result['section'];
    }
}
