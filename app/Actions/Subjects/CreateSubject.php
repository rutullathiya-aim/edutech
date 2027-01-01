<?php

namespace App\Actions\Subjects;

use App\Actions\Subjects\Concerns\InteractsWithSubjectActions;
use App\Actions\Subjects\Concerns\ValidatesSubjectPayload;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Create a new school subject for the active school.
 *
 * @phpstan-import-type SubjectInput from ValidatesSubjectPayload
 */
class CreateSubject
{
    use InteractsWithSubjectActions, ValidatesSubjectPayload;

    /**
     * Authorize, lock the school row, validate atomically, and create a new subject.
     *
     * @param  SubjectInput  $input
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School>
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): Subject
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Subject::class);

        try {
            $createdSubject = $this->transactionWithBackoff(function () use ($actor, $school, $input): Subject {
                $this->lockSchool($school->id);
                $this->authorizeLockedActor($actor, $school->id, 'create', Subject::class);

                $validated = $this->validateSubjectPayload(
                    $input,
                    allowInactive: false,
                    schoolId: $school->id,
                );

                $createdSubject = new Subject([
                    'name' => $validated['name'],
                    'code' => $validated['code'],
                    'kind' => $validated['kind'],
                ]);
                $createdSubject->school_id = $school->id;
                $createdSubject->status = $validated['status'];
                $createdSubject->save();

                return $createdSubject;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $createdSubject->refresh();
    }
}
