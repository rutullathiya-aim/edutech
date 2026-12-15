<?php

namespace App\Actions\AcademicYears;

use App\Actions\AcademicYears\Concerns\InteractsWithAcademicYearActions;
use App\Actions\AcademicYears\Concerns\ValidatesAcademicYearPayload;
use App\Enums\AcademicYearStatus;
use App\Models\AcademicYear;
use App\Models\User;
use App\Tenant\CurrentSchool;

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
     */
    public function handle(User $actor, array $input): AcademicYear
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', AcademicYear::class);

        $createdYear = $this->transactionWithBackoff(function () use ($actor, $school, $input): AcademicYear {
            $this->lockSchool($school->id);
            $this->authorizeLockedActor($actor, $school->id, 'create', AcademicYear::class);

            $validated = $this->validateAcademicYearPayload($input, allowClosed: false, schoolId: $school->id);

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
                $previousCurrentYear = $this->demotePreviousCurrentYear($createdYear);
                $createdYear->is_current = true;
            }

            $createdYear->save();

            if ($isCurrent) {
                $this->recordMarkedCurrentActivity($actor, $createdYear, $previousCurrentYear);
            }

            return $createdYear;
        });

        return $createdYear->refresh();
    }
}
