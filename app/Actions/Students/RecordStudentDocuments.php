<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Enums\AdmissionDocument;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RecordStudentDocuments
{
    use InteractsWithStudentRecords;

    /**
     * Record which expected admission documents the office now holds; newly ticked ones are dated today and unticked ones become pending again.
     *
     * @param  list<mixed>  $receivedDocuments  AdmissionDocument values currently ticked on the checklist
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Student>
     * @throws ValidationException
     */
    public function handle(User $actor, Student $student, array $receivedDocuments): Student
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureStudentBelongsToSchool($student, $school->id);
        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        return $this->transactionWithBackoff(function () use ($actor, $student, $school, $receivedDocuments): Student {
            $lockedSchool = $this->lockSchool($school->id);
            $lockedStudent = $this->lockAndAuthorizeStudent($actor, $lockedSchool->id, $student);

            $expected = $lockedStudent->expectedDocuments(Gate::forUser($actor)->allows('viewSensitive', $lockedStudent));
            $expectedValues = array_map(static fn (AdmissionDocument $document): string => $document->value, $expected);

            $ticked = [];

            foreach ($receivedDocuments as $value) {
                if (! is_string($value) || ! in_array($value, $expectedValues, true)) {
                    throw ValidationException::withMessages([
                        'documents' => __('Choose only documents listed for this student.'),
                    ]);
                }

                $ticked[$value] = true;
            }

            $received = $lockedStudent->documents_received ?? [];
            $today = $lockedSchool->today()->toDateString();
            $added = [];
            $removed = [];

            foreach ($expectedValues as $value) {
                $wasReceived = isset($received[$value]);

                if (isset($ticked[$value]) && ! $wasReceived) {
                    $received[$value] = $today;
                    $added[] = $value;
                } elseif (! isset($ticked[$value]) && $wasReceived) {
                    unset($received[$value]);
                    $removed[] = $value;
                }
            }

            if ($added === [] && $removed === []) {
                return $lockedStudent;
            }

            $lockedStudent->documents_received = $received !== [] ? $received : null;
            $lockedStudent->save();

            $loggableAdded = $this->loggableDocuments($added);
            $loggableRemoved = $this->loggableDocuments($removed);

            activity('student')
                ->causedBy($actor)
                ->performedOn($lockedStudent)
                ->event('documents_updated')
                ->withProperties([
                    'received' => $loggableAdded,
                    'marked_pending' => $loggableRemoved,
                    'sensitive_documents_changed' => count($added) + count($removed) - count($loggableAdded) - count($loggableRemoved),
                ])
                ->log('Admission documents updated');

            return $lockedStudent->refresh();
        });
    }

    /**
     * Keep only document names that reveal nothing sensitive; the others are logged as a count.
     *
     * @param  list<string>  $documentValues
     * @return list<string>
     */
    private function loggableDocuments(array $documentValues): array
    {
        return array_values(array_filter(
            $documentValues,
            static fn (string $value): bool => AdmissionDocument::from($value)->revealsSensitiveData() === false,
        ));
    }
}
