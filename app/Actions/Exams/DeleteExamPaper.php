<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Models\Exam;
use App\Models\ExamPaper;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Delete a paper and its parts from an unlocked exam, as long as no marks were entered for it.
 */
class DeleteExamPaper
{
    use InteractsWithExamActions;

    /**
     * Message shown when deleting a paper that already has marks.
     */
    public const string HAS_MARKS_MESSAGE = 'Marks have been entered for this paper, so it cannot be deleted.';

    /**
     * Authorize, lock the year, exam, and paper, check no marks exist, and delete the paper.
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, ExamPaper $paper, mixed $expectedVersion): void
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if ($exam->school_id !== $school->id || $paper->school_id !== $school->id || $paper->exam_id !== $exam->id) {
            throw (new ModelNotFoundException)->setModel(ExamPaper::class, [$paper->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $exam);

        $this->transactionWithBackoff(function () use ($actor, $school, $exam, $paper, $expectedVersion): void {
            ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);

            $lockedPaper = ExamPaper::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('exam_id', $lockedExam->id)
                ->whereKey($paper->id)
                ->lockForUpdate()
                ->with(['components' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class)])
                ->firstOrFail();

            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

            $this->ensureYearOpen($lockedYear);
            $this->ensureExamUnlocked($lockedExam);

            if (! is_string($expectedVersion) || ! hash_equals($lockedPaper->versionToken(), $expectedVersion)) {
                throw ValidationException::withMessages([
                    'paper' => __(SaveExamPaper::STALE_PAPER_MESSAGE),
                ]);
            }

            if ($this->papersHaveMarks($school->id, [$lockedPaper->id])) {
                throw ValidationException::withMessages([
                    'paper' => __(self::HAS_MARKS_MESSAGE),
                ]);
            }

            $lockedPaper->delete();
        });
    }
}
