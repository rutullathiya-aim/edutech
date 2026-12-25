<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Actions\Exams\Concerns\ValidatesExamPayload;
use App\Models\Exam;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Rename an exam or change its term while it is unlocked and its academic year is open.
 *
 * @phpstan-import-type ExamInput from ValidatesExamPayload
 */
class UpdateExam
{
    use InteractsWithExamActions, ValidatesExamPayload;

    /**
     * Authorize, lock the year and exam, validate, and save the exam's name and term.
     *
     * @param  ExamInput  $input
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, array $input): Exam
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if ($exam->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Exam::class, [$exam->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $exam);

        try {
            $updatedExam = $this->transactionWithBackoff(function () use ($actor, $school, $exam, $input): Exam {
                ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

                $this->ensureExpectedExamVersion($lockedExam, $input['expected_version'] ?? null);
                $this->ensureYearOpen($lockedYear);
                $this->ensureExamUnlocked($lockedExam);

                $details = $this->validateExamDetails($input, $school->id, $lockedYear->id, $lockedExam->id);

                $lockedExam->fill([
                    'name' => $details['name'],
                    'term' => $details['term'],
                ]);

                if ($lockedExam->isDirty()) {
                    $lockedExam->save();
                }

                return $lockedExam;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $updatedExam->refresh();
    }
}
