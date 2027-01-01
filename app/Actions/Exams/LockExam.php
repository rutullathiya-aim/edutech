<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Models\Exam;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Lock an exam so its marks are final: nobody can enter or change marks, or change its setup, until it is unlocked.
 *
 * Marks saves hold the exam row for share, so locking waits for saves already in progress and every later save
 * finds the exam locked. The exam's grade scales are held for share too, so their grades cannot change meanwhile.
 *
 * Lock order: academic_year (shared) -> exam -> grade_scale(s) (shared) -> membership.
 */
class LockExam
{
    use InteractsWithExamActions;

    /**
     * Message shown when the exam was locked in another session.
     */
    public const string ALREADY_LOCKED_MESSAGE = 'This exam is already locked.';

    /**
     * Authorize, lock the year and exam rows, and record who locked the exam and when.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, mixed $expectedVersion): Exam
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if ($exam->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Exam::class, [$exam->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $exam);

        $lockedExam = $this->transactionWithBackoff(function () use ($actor, $school, $exam, $expectedVersion): Exam {
            ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
            $this->lockGradeScalesOfExam($school->id, $lockedExam->id);
            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

            $this->ensureExpectedExamVersion($lockedExam, $expectedVersion);
            $this->ensureYearOpen($lockedYear);

            if ($lockedExam->isLocked()) {
                throw ValidationException::withMessages([
                    'exam' => __(self::ALREADY_LOCKED_MESSAGE),
                ]);
            }

            $lockedExam->forceFill([
                'locked_at' => CarbonImmutable::now(),
                'locked_by' => $actor->id,
            ])->save();

            activity('exam')
                ->causedBy($actor)
                ->performedOn($lockedExam)
                ->event('exam_locked')
                ->log('Exam locked');

            return $lockedExam;
        });

        return $lockedExam->refresh();
    }
}
