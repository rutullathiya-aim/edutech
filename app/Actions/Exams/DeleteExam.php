<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Models\Exam;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Delete an unlocked exam with no marks entered, together with its classes and papers.
 */
class DeleteExam
{
    use InteractsWithExamActions;

    /**
     * Message shown when deleting an exam that already has marks.
     */
    public const string HAS_MARKS_MESSAGE = 'Marks have been entered for this exam, so it cannot be deleted.';

    /**
     * Authorize, lock the year and exam, check no marks exist, and delete the exam.
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, mixed $expectedVersion): void
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if ($exam->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Exam::class, [$exam->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'delete', $exam);

        $this->transactionWithBackoff(function () use ($actor, $school, $exam, $expectedVersion): void {
            ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
            $this->authorizeLockedActor($actor, $school->id, 'delete', $lockedExam);

            $this->ensureExpectedExamVersion($lockedExam, $expectedVersion);
            $this->ensureYearOpen($lockedYear);
            $this->ensureExamUnlocked($lockedExam);

            if ($this->papersHaveMarks($school->id, $this->paperIdsOf($school->id, $lockedExam->id))) {
                throw ValidationException::withMessages([
                    'exam' => __(self::HAS_MARKS_MESSAGE),
                ]);
            }

            $lockedExam->delete();
        });
    }
}
