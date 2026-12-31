<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Actions\Students\Concerns\ValidatesStudentPayload;
use App\Actions\Students\Data\UpdateStudentResult;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\Spreadsheet;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateStudent
{
    use InteractsWithStudentRecords, ValidatesStudentPayload;

    /**
     * Admission-register fields that only a principal-level user may correct, and only with a recorded reason.
     *
     * @var list<string>
     */
    public const array IDENTITY_FIELDS = ['name', 'date_of_birth'];

    /**
     * Update a student's profile attributes (including editable admission number) inside the current school.
     *
     * Correcting the name or date of birth needs the students.correct_identity permission and a `correction_reason`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Student>
     * @throws ValidationException
     */
    public function handle(User $actor, Student $student, array $data): UpdateStudentResult
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureStudentBelongsToSchool($student, $school->id);
        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        $expectedVersion = $data['expected_version'] ?? null;
        $correctionReason = $data['correction_reason'] ?? null;
        $normalized = $this->normalizeStudentInput(Arr::except($data, ['expected_version', 'correction_reason']));
        $attemptedAdmissionNo = (string) ($normalized['admission_no'] ?? '');

        try {
            /** @var array{student: Student, changed: bool, identity_corrected: bool} $outcome */
            $outcome = $this->transactionWithBackoff(function () use (
                $actor,
                $student,
                $school,
                $normalized,
                $attemptedAdmissionNo,
                $expectedVersion,
                $correctionReason,
            ): array {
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
                    ['name.regex' => $this->studentNameRegexMessage()],
                );

                $lockedStudent->fill($validated);

                $correctedFields = array_values(array_filter(
                    self::IDENTITY_FIELDS,
                    static fn (string $field): bool => $lockedStudent->isDirty($field),
                ));
                $reason = null;

                if ($correctedFields !== []) {
                    $this->authorizeLockedActor($actor, $lockedSchool->id, 'correctIdentity', $lockedStudent);
                    $reason = $this->validateCorrectionReason($correctionReason);
                }

                $changed = $lockedStudent->isDirty();

                if ($changed) {
                    $lockedStudent->save();
                }

                if ($correctedFields !== []) {
                    activity('student')
                        ->causedBy($actor)
                        ->performedOn($lockedStudent)
                        ->event('student_identity_corrected')
                        ->withProperties(['fields' => $correctedFields, 'reason' => $reason])
                        ->log('Student name or date of birth corrected');
                }

                return [
                    'student' => $lockedStudent->refresh(),
                    'changed' => $changed,
                    'identity_corrected' => $correctedFields !== [],
                ];
            });
        } catch (QueryException $exception) {
            $this->rethrowFriendlyStudentConstraintException($actor, $exception, $attemptedAdmissionNo);
        }

        return new UpdateStudentResult(
            student: $outcome['student'],
            changed: $outcome['changed'],
            identityCorrected: $outcome['identity_corrected'],
        );
    }

    /**
     * Validate the reason recorded with a name or date-of-birth correction.
     */
    private function validateCorrectionReason(mixed $reason): string
    {
        $trimmed = is_string($reason) ? trim($reason) : '';

        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'correction_reason' => __('Enter why the name or date of birth is being corrected, for example the document it was checked against.'),
            ]);
        }

        if (mb_strlen($trimmed, 'UTF-8') > 255) {
            throw ValidationException::withMessages([
                'correction_reason' => __('The reason may not be longer than 255 characters.'),
            ]);
        }

        if (Spreadsheet::startsWithDisallowedFormulaCharacter($trimmed)) {
            throw ValidationException::withMessages([
                'correction_reason' => __('The reason cannot start with = or @.'),
            ]);
        }

        return $trimmed;
    }
}
