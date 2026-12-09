<?php

namespace App\Actions\Sections;

use App\Actions\Sections\Concerns\InteractsWithSectionActions;
use App\Actions\Sections\Concerns\ValidatesSectionPayload;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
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
     * Authorize, lock school/year/section rows, enforce concurrency and linked-data locks, and update the section.
     *
     * @param  SectionInput  $input
     */
    public function handle(User $actor, Section $section, array $input): Section
    {
        $school = CurrentSchool::getOrFail();

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $section);

        try {
            return $this->transactionWithBackoff(function () use ($actor, $school, $section, $input): Section {
                $this->lockSchool($school->id);
                $lockedYear = $this->lockAcademicYearForSection($school->id, $section->academic_year_id);
                $lockedSection = $this->lockSection($school->id, $section->id);
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedSection);

                $this->ensureExpectedVersion($lockedSection, $input['expected_version'] ?? null);

                if ($lockedYear->isClosed()) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => __('Sections in a closed academic year cannot be edited.'),
                    ]);
                }

                // Academic year stays immutable on update so existing enrollments cannot shift years.
                $updateInput = $input;
                $updateInput['academic_year_id'] = $lockedSection->academic_year_id;

                $normalized = $this->normalizeSectionInput(
                    $updateInput,
                    $lockedSection->academic_year_id,
                    $lockedSection->class_id,
                );

                $classChanged = array_key_exists('class_id', $input) && $normalized['class_id'] !== $lockedSection->class_id;
                $nameChanged = array_key_exists('name', $input) && $normalized['name'] !== $lockedSection->name;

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

                $validated = $this->validateSectionPayload(
                    $updateInput,
                    ignoreSectionId: $lockedSection->id,
                    schoolId: $school->id,
                    checkAcademicYear: false,
                    checkClass: $classChanged,
                    checkNameUniqueness: $classChanged || $nameChanged,
                    defaultAcademicYearId: $lockedSection->academic_year_id,
                    defaultClassId: $lockedSection->class_id,
                );

                $lockedSection->fill([
                    'class_id' => $validated['class_id'],
                    'name' => $validated['name'],
                    'capacity' => $validated['capacity'],
                    'room' => $validated['room'],
                ]);

                if ($lockedSection->isDirty()) {
                    $lockedSection->save();
                }

                return $lockedSection;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => __('A section with this name already exists for the selected class and academic year.'),
            ]);
        }
    }
}
