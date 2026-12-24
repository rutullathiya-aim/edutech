<?php

namespace App\Actions\Sections;

use App\Actions\Sections\Concerns\InteractsWithSectionActions;
use App\Actions\Sections\Concerns\ValidatesSectionPayload;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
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
     */
    public function handle(User $actor, Section $section, array $input): Section
    {
        $school = CurrentSchool::getOrFail();

        // Enforce class-level manage ability (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'create', Section::class);

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $section);

        $rawTeacherInput = array_key_exists('class_teacher_user_id', $input) ? $input['class_teacher_user_id'] : null;
        $prelockTeacherUserId = is_string($rawTeacherInput) && Str::isUlid(trim($rawTeacherInput))
            ? trim($rawTeacherInput)
            : null;

        try {
            /** @var array{section: Section, saved: bool} $result */
            $result = $this->transactionWithBackoff(function () use ($actor, $school, $section, $input, $prelockTeacherUserId): array {
                // Canonical lock order: school -> academic_year -> section -> membership(s) sorted by id ASC.
                $this->lockSchool($school->id);
                $lockedYear = $this->lockAcademicYearForSection($school->id, $section->academic_year_id);
                $lockedSection = $this->lockSection($school->id, $section->id);
                $lockedMemberships = $this->lockActorAndTargetMemberships(
                    $actor,
                    $school->id,
                    $prelockTeacherUserId !== $lockedSection->class_teacher_user_id ? $prelockTeacherUserId : null,
                );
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
                    $lockedSection->capacity,
                    useDefaultCapacity: true,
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

                if ($teacherChanged && $validated['class_teacher_user_id'] !== null) {
                    $this->ensureActiveClassTeacherMembership(
                        $school->id,
                        $validated['class_teacher_user_id'],
                        $lockedMemberships['target'],
                        membershipPrechecked: $prelockTeacherUserId === $validated['class_teacher_user_id'],
                    );
                }

                $lockedSection->fill([
                    'class_id' => $validated['class_id'],
                    'name' => $validated['name'],
                    'capacity' => $validated['capacity'],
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
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => __('A section with this name already exists for the selected class and academic year.'),
            ]);
        }

        return $result['saved'] ? $result['section']->refresh() : $result['section'];
    }
}
