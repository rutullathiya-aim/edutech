<?php

namespace App\Actions\AcademicYears;

use App\Actions\AcademicYears\Concerns\InteractsWithAcademicYearActions;
use App\Actions\AcademicYears\Concerns\ValidatesAcademicYearPayload;
use App\Enums\AcademicYearStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Create a new academic year for the active school.
 *
 * @phpstan-import-type AcademicYearInput from ValidatesAcademicYearPayload
 */
class CreateAcademicYear
{
    use InteractsWithAcademicYearActions, ValidatesAcademicYearPayload;

    /**
     * Authorize, lock the school row, validate atomically, and create a new academic year.
     *
     * @param  AcademicYearInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School>
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): AcademicYear
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', AcademicYear::class);

        $normalized = $this->normalizeAcademicYearInput($input);
        $requestsCurrent = is_string($normalized['status'])
            && AcademicYearStatus::tryFrom($normalized['status']) === AcademicYearStatus::Current;

        try {
            $createdYear = $this->transactionWithBackoff(function () use ($actor, $school, $normalized, $requestsCurrent): AcademicYear {
                // Canonical lock order: school -> academic_year(s) -> membership.
                $this->lockSchool($school->id);
                $prelockedCurrent = $requestsCurrent ? $this->lockCurrentAcademicYear($school->id) : null;
                $this->authorizeLockedActor($actor, $school->id, 'create', AcademicYear::class);

                $validated = $this->validateNormalizedAcademicYearPayload($normalized, allowClosed: false, schoolId: $school->id);

                $isCurrent = $validated['status'] === AcademicYearStatus::Current;
                $previousCurrentYear = null;

                $createdYear = new AcademicYear([
                    'name' => $validated['name'],
                    'starts_on' => $validated['starts_on'],
                    'ends_on' => $validated['ends_on'],
                ]);
                $createdYear->school_id = $school->id;
                $createdYear->is_current = false;

                if ($isCurrent) {
                    $this->authorizeForSchool($actor, $school->id, 'makeCurrent', $createdYear);
                    $previousCurrentYear = $this->demotePreviousCurrentYear($createdYear, $prelockedCurrent);
                    $createdYear->is_current = true;
                }

                $createdYear->save();

                if ($isCurrent) {
                    $this->recordMarkedCurrentActivity($actor, $createdYear, $previousCurrentYear);
                }

                return $createdYear;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $createdYear->refresh();
    }
}
