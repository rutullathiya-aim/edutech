<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Concerns\ValidatesStudentPayload;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class UpdateStudent
{
    use InteractsWithStudentRecords, ValidatesStudentPayload;

    /**
     * Update a student's profile attributes (including editable admission number) inside the current school.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Student $student, array $data): Student
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureStudentBelongsToSchool($student, $school->id);
        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        $expectedVersion = $data['expected_version'] ?? null;
        $normalized = $this->normalizeStudentInput(Arr::except($data, ['expected_version']));
        $attemptedAdmissionNo = (string) ($normalized['admission_no'] ?? '');

        try {
            return $this->transactionWithBackoff(function () use (
                $actor,
                $student,
                $school,
                $normalized,
                $attemptedAdmissionNo,
                $expectedVersion,
            ): Student {
                $lockedSchool = $this->lockSchool($school->id);
                $lockedStudent = $this->lockAndAuthorizeStudent($actor, $lockedSchool->id, $student);

                $this->ensureExpectedVersion($lockedStudent, $expectedVersion);

                $payload = Gate::forUser($actor)->allows('viewSensitive', $lockedStudent)
                    ? $normalized
                    : Arr::except($normalized, Student::VIEW_SENSITIVE_FIELDS);

                $validated = $this->validateWithFriendlyAdmissionSuggestion(
                    $actor,
                    $lockedSchool->id,
                    $payload,
                    $this->studentProfileRules(
                        $lockedSchool->id,
                        $lockedStudent->id,
                        $payload['date_of_birth'] ?? null,
                    ),
                    $attemptedAdmissionNo,
                    $lockedStudent->id,
                );

                $lockedStudent->fill($validated);

                if ($lockedStudent->isDirty()) {
                    $lockedStudent->save();
                }

                return $lockedStudent->refresh();
            });
        } catch (QueryException $exception) {
            $this->rethrowFriendlyStudentConstraintException($actor, $exception, $attemptedAdmissionNo);
        }
    }
}
