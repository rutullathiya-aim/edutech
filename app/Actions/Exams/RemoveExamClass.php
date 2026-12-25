<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Remove a class and its papers from an unlocked exam, as long as no marks were entered for it.
 */
class RemoveExamClass
{
    use InteractsWithExamActions;

    /**
     * Message shown when removing a class that already has marks.
     */
    public const string HAS_MARKS_MESSAGE = 'Marks have been entered for this class, so it cannot be removed from the exam.';

    /**
     * Message shown when removing the only class of an exam.
     */
    public const string LAST_CLASS_MESSAGE = 'An exam needs at least one class. Delete the exam instead.';

    /**
     * Authorize, lock the year, exam, and class, check no marks exist, and remove the class.
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, ExamClass $examClass): void
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if ($exam->school_id !== $school->id || $examClass->school_id !== $school->id || $examClass->exam_id !== $exam->id) {
            throw (new ModelNotFoundException)->setModel(ExamClass::class, [$examClass->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $exam);

        $this->transactionWithBackoff(function () use ($actor, $school, $exam, $examClass): void {
            ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
            $lockedClass = $this->lockExamClass($school->id, $lockedExam->id, $examClass->id);
            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

            $this->ensureYearOpen($lockedYear);
            $this->ensureExamUnlocked($lockedExam);

            if ($lockedExam->examClasses()->withoutGlobalScopes()->where('school_id', $school->id)->count() <= 1) {
                throw ValidationException::withMessages([
                    'exam' => __(self::LAST_CLASS_MESSAGE),
                ]);
            }

            if ($this->papersHaveMarks($school->id, $this->paperIdsOf($school->id, $lockedExam->id, $lockedClass->id))) {
                throw ValidationException::withMessages([
                    'exam' => __(self::HAS_MARKS_MESSAGE),
                ]);
            }

            $lockedClass->delete();
        });
    }
}
