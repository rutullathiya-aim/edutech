<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Change the grade scale one class's results use in an unlocked exam.
 */
class UpdateExamClassScale
{
    use InteractsWithExamActions;

    /**
     * Authorize, lock the year, exam, class, and scale, and switch the class to the scale.
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, ExamClass $examClass, mixed $gradeScaleId): ExamClass
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if ($exam->school_id !== $school->id || $examClass->school_id !== $school->id || $examClass->exam_id !== $exam->id) {
            throw (new ModelNotFoundException)->setModel(ExamClass::class, [$examClass->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $exam);

        if (! is_string($gradeScaleId) || ! Str::isUlid($gradeScaleId)) {
            throw ValidationException::withMessages([
                'grade_scale_id' => __('Select a grade scale from the list.'),
            ]);
        }

        return $this->transactionWithBackoff(function () use ($actor, $school, $exam, $examClass, $gradeScaleId): ExamClass {
            ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
            $lockedClass = $this->lockExamClass($school->id, $lockedExam->id, $examClass->id);
            $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

            $this->ensureYearOpen($lockedYear);
            $this->ensureExamUnlocked($lockedExam);

            try {
                $gradeScale = $this->lockGradeScaleForShare($school->id, $gradeScaleId);
            } catch (ModelNotFoundException) {
                throw ValidationException::withMessages([
                    'grade_scale_id' => __('Select a grade scale from the list.'),
                ]);
            }

            $lockedClass->grade_scale_id = $gradeScale->id;

            if ($lockedClass->isDirty('grade_scale_id')) {
                $lockedClass->save();
            }

            return $lockedClass;
        });
    }
}
