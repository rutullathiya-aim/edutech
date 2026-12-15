<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChangeSection
{
    use InteractsWithStudentRecords;

    /**
     * Move an existing enrollment to another section within the same academic year in place.
     */
    public function handle(
        User $actor,
        Enrollment $enrollment,
        Section $section,
        ?int $rollNumber = null,
    ): Enrollment {
        $school = CurrentSchool::getOrFail();

        if ($enrollment->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollment->id]);
        }

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        Gate::forUser($actor)->authorize('update', $enrollment);

        try {
            return DB::transaction(function () use ($actor, $school, $enrollment, $section, $rollNumber): Enrollment {
                $lockedSchool = $this->lockSchool($school->id);
                $this->ensureActiveMember($actor, $lockedSchool->id);

                $lockedEnrollment = Enrollment::query()
                    ->where('school_id', $lockedSchool->id)
                    ->whereKey($enrollment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                Gate::forUser($actor)->authorize('update', $lockedEnrollment);

                if (! $lockedEnrollment->isActive()) {
                    throw ValidationException::withMessages([
                        'section_id' => __('Only active enrollments can change sections.'),
                    ]);
                }

                $lockedTargetSection = Section::query()
                    ->where('school_id', $lockedSchool->id)
                    ->whereKey($section->id)
                    ->firstOrFail();

                if ($lockedTargetSection->academic_year_id !== $lockedEnrollment->academic_year_id) {
                    throw ValidationException::withMessages([
                        'section_id' => __('Cannot move an enrollment to a section in a different academic year.'),
                    ]);
                }

                $lockedSection = $this->lockAndVerifyEnrollableSection(
                    $lockedEnrollment->academic_year_id,
                    $lockedTargetSection->id,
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
                                ->where(fn ($query) => $query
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
            }, self::TRANSACTION_ATTEMPTS);
        } catch (QueryException $exception) {
            $this->rethrowFriendlyStudentConstraintException($actor, $exception, '');
        }
    }
}
