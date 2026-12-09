<?php

namespace App\Actions\Sections;

use App\Actions\Sections\Concerns\InteractsWithSectionActions;
use App\Actions\Sections\Concerns\ValidatesSectionPayload;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create a new class section within an open academic year of the active school.
 *
 * @phpstan-import-type SectionInput from ValidatesSectionPayload
 */
class CreateSection
{
    use InteractsWithSectionActions, ValidatesSectionPayload;

    /**
     * Authorize, lock the school and target academic year, validate atomically, and create a new section.
     *
     * @param  SectionInput  $input
     */
    public function handle(User $actor, array $input): Section
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Section::class);

        $normalized = $this->normalizeSectionInput($input);

        try {
            return $this->transactionWithBackoff(function () use ($actor, $school, $input, $normalized): Section {
                $this->lockSchool($school->id);
                $this->authorizeLockedActor($actor, $school->id, 'create', Section::class);

                if (is_string($normalized['academic_year_id']) && Str::isUlid($normalized['academic_year_id'])) {
                    $this->tryLockAcademicYearForSection($school->id, $normalized['academic_year_id']);
                }

                $validated = $this->validateSectionPayload($input, schoolId: $school->id);

                return Section::create($validated);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => __('A section with this name already exists for the selected class and academic year.'),
            ]);
        }
    }
}
