<?php

namespace App\Actions\Sections;

use App\Actions\Sections\Concerns\InteractsWithSectionActions;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Delete an unused section within an open academic year of the active school.
 */
class DeleteSection
{
    use InteractsWithSectionActions;

    /**
     * Message shown when attempting to delete a section in a closed academic year.
     */
    public const string CLOSED_YEAR_MESSAGE = 'Sections in a closed academic year cannot be deleted.';

    /**
     * Delete a section inside an open academic year when no enrollments or attendance sessions depend on it.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|AcademicYear|Section>
     * @throws ValidationException
     */
    public function handle(User $actor, Section $section, ?string $expectedVersion = null): void
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Section::class);

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'delete', $section);

        $this->transactionWithBackoff(function () use ($actor, $school, $section, $expectedVersion): void {
            $this->lockSchool($school->id);
            $lockedYear = $this->lockAcademicYearForSection($school->id, $section->academic_year_id);
            $lockedSection = $this->lockSection($school->id, $section->id);
            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedSection);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
                ]);
            }

            $this->ensureExpectedVersion($lockedSection, $expectedVersion);

            if ($lockedSection->hasLinkedData()) {
                throw ValidationException::withMessages([
                    'section' => __('Cannot delete a section that already has enrollments or attendance sessions.'),
                ]);
            }

            $lockedSection->delete();
        });
    }
}
