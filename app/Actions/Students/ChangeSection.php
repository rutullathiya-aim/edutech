<?php

namespace App\Actions\Students;

use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Data\ChangeSectionResult;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChangeSection
{
    use InteractsWithStudentRecords;

    /**
     * Move an existing enrollment to another section within the same academic year in place.
     *
     * Requires the enrollment version token read when the edit started, so concurrent moves are never silently overwritten.
     * A section in another class is a class correction: it needs $allowClassChange, is recorded in the audit log, and
     * re-bills the student's fees for the new class once the move has committed.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|AcademicYear|Enrollment|Section|SchoolClass>
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        Section $section,
        ?int $rollNumber,
        string $expectedVersion,
        bool $allowClassChange = false,
        ?GenerateFeeCharges $generateFeeCharges = null,
    ): ChangeSectionResult {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $enrollment);

        try {
            /** @var array{enrollment: Enrollment, class_changed: bool} $moved */
            $moved = $this->transactionWithBackoff(function () use ($actor, $school, $enrollment, $section, $rollNumber, $expectedVersion, $allowClassChange): array {
                $lockedSchool = $this->lockSchool($school->id);

                $lockedAcademicYear = AcademicYear::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->whereKey($enrollment->academic_year_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedEnrollment = Enrollment::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->where('academic_year_id', $lockedAcademicYear->id)
                    ->whereKey($enrollment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->authorizeLockedActor($actor, $lockedSchool->id, 'update', $lockedEnrollment);

                if ($expectedVersion === '' || ! hash_equals($lockedEnrollment->versionToken(), $expectedVersion)) {
                    throw ValidationException::withMessages([
                        'enrollment' => __('This placement was updated in another session. Reload the page and try again.'),
                    ]);
                }

                if (! $lockedEnrollment->isActive()) {
                    throw ValidationException::withMessages([
                        'section_id' => __('Only active enrollments can change sections.'),
                    ]);
                }

                $targetSection = Section::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->whereKey($section->id)
                    ->firstOrFail();

                if ($targetSection->academic_year_id !== $lockedAcademicYear->id) {
                    throw ValidationException::withMessages([
                        'section_id' => __('Cannot move an enrollment to a section in a different academic year.'),
                    ]);
                }

                $lockedSection = $this->lockAndVerifySectionWithinLockedYear(
                    $lockedSchool->id,
                    $lockedAcademicYear,
                    $targetSection->id,
                );

                $currentSection = Section::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $lockedSchool->id)
                    ->whereKey($lockedEnrollment->section_id)
                    ->firstOrFail();

                $classChanged = $currentSection->class_id !== $lockedSection->class_id;

                if ($classChanged && ! $allowClassChange) {
                    throw ValidationException::withMessages([
                        'section_id' => __('This section is in a different class. Moving a student to another class is a correction: confirm it to continue, and the student\'s fees will be billed again for the new class.'),
                    ]);
                }

                Validator::make(
                    ['roll_number' => $rollNumber],
                    [
                        'roll_number' => [
                            'bail',
                            'nullable',
                            'integer',
                            'min:1',
                            'max:65535',
                            Rule::unique(Enrollment::class, 'roll_number')
                                ->where(static fn ($query) => $query
                                    ->where('school_id', $lockedSchool->id)
                                    ->where('section_id', $lockedSection->id))
                                ->ignore($lockedEnrollment->id),
                        ],
                    ],
                )->validate();

                $lockedEnrollment->section_id = $lockedSection->id;
                $lockedEnrollment->roll_number = $rollNumber;

                if ($lockedEnrollment->isDirty()) {
                    $lockedEnrollment->save();
                }

                if ($classChanged) {
                    $this->logClassCorrection($actor, $lockedSchool->id, $lockedEnrollment, $currentSection, $lockedSection);
                }

                return [
                    'enrollment' => $lockedEnrollment->refresh(),
                    'class_changed' => $classChanged,
                ];
            });
        } catch (QueryException $exception) {
            $this->rethrowFriendlyStudentConstraintException($actor, $exception, '');
        }

        if (! $moved['class_changed']) {
            return new ChangeSectionResult($moved['enrollment']);
        }

        return new ChangeSectionResult(
            enrollment: $moved['enrollment'],
            classChanged: true,
            feeSync: $this->syncEnrollmentFees($actor, $moved['enrollment'], $generateFeeCharges),
        );
    }

    /**
     * Record a class correction with both classes named, since it changes the student's fees and exam class.
     */
    private function logClassCorrection(
        User $actor,
        string $schoolId,
        Enrollment $lockedEnrollment,
        Section $fromSection,
        Section $toSection,
    ): void {
        $classNames = SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey([$fromSection->class_id, $toSection->class_id])
            ->pluck('name', 'id');

        activity('student')
            ->causedBy($actor)
            ->performedOn($lockedEnrollment)
            ->event('class_changed')
            ->withProperties([
                'student_id' => $lockedEnrollment->student_id,
                'enrollment_id' => $lockedEnrollment->id,
                'from_class_id' => $fromSection->class_id,
                'from_class' => $classNames[$fromSection->class_id] ?? null,
                'from_section_id' => $fromSection->id,
                'to_class_id' => $toSection->class_id,
                'to_class' => $classNames[$toSection->class_id] ?? null,
                'to_section_id' => $toSection->id,
            ])
            ->log('Student moved to another class');
    }
}
