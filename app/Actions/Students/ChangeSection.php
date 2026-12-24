<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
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
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        Section $section,
        ?int $rollNumber,
        string $expectedVersion,
    ): Enrollment {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $enrollment);

        try {
            return $this->transactionWithBackoff(function () use ($actor, $school, $enrollment, $section, $rollNumber, $expectedVersion): Enrollment {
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

                return $lockedEnrollment->refresh();
            });
        } catch (QueryException $exception) {
            $this->rethrowFriendlyStudentConstraintException($actor, $exception, '');
        }
    }
}
