<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Models\Exam;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Unlock a locked exam so its marks and setup can change again, logging when and by whom it had been locked.
 *
 * An exam in a closed academic year stays final and cannot be unlocked.
 */
class UnlockExam
{
    use InteractsWithExamActions;

    /**
     * Message shown when the exam was unlocked in another session.
     */
    public const string NOT_LOCKED_MESSAGE = 'This exam is not locked.';

    /**
     * Authorize, lock the year and exam rows, and clear the exam's lock.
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

        $unlockedExam = $this->transactionWithBackoff(function () use ($actor, $school, $exam, $expectedVersion): Exam {
            ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

            $this->ensureExpectedExamVersion($lockedExam, $expectedVersion);
            $this->ensureYearOpen($lockedYear);

            if (! $lockedExam->isLocked()) {
                throw ValidationException::withMessages([
                    'exam' => __(self::NOT_LOCKED_MESSAGE),
                ]);
            }

            $previousLock = [
                'locked_at' => $lockedExam->locked_at?->toIso8601String(),
                'locked_by' => $lockedExam->locked_by,
            ];

            $lockedExam->forceFill([
                'locked_at' => null,
                'locked_by' => null,
            ])->save();

            activity('exam')
                ->causedBy($actor)
                ->performedOn($lockedExam)
                ->event('exam_unlocked')
                ->withProperties($previousLock)
                ->log('Exam unlocked');

            return $lockedExam;
        });

        return $unlockedExam->refresh();
    }
}
