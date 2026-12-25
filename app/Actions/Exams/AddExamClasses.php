<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Actions\Exams\Concerns\ValidatesExamPayload;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Add more classes to an unlocked exam in an open year; each starts with the school's default grade scale.
 */
class AddExamClasses
{
    use InteractsWithExamActions, ValidatesExamPayload;

    /**
     * Authorize, lock the year and exam, validate the picked classes, and add them.
     *
     * @return list<ExamClass>
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, mixed $classIds): array
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if ($exam->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Exam::class, [$exam->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $exam);

        try {
            return $this->transactionWithBackoff(function () use ($actor, $school, $exam, $classIds): array {
                ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

                $this->ensureYearOpen($lockedYear);
                $this->ensureExamUnlocked($lockedExam);

                $existingClassIds = [];

                $existingClasses = ExamClass::query()
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $school->id)
                    ->where('exam_id', $lockedExam->id)
                    ->get(['class_id']);

                foreach ($existingClasses as $existingClass) {
                    $existingClassIds[] = $existingClass->class_id;
                }

                if (count($existingClassIds) + (is_array($classIds) ? count($classIds) : 0) > self::MAX_EXAM_CLASSES) {
                    throw ValidationException::withMessages([
                        'class_ids' => __('An exam can cover at most :max classes.', ['max' => self::MAX_EXAM_CLASSES]),
                    ]);
                }

                $validatedClassIds = $this->validateExamClassIds($classIds, $school->id, $lockedYear->id, $existingClassIds);
                $defaultScale = $this->lockDefaultGradeScale($school->id, 'class_ids');

                $addedClasses = [];

                foreach ($validatedClassIds as $classId) {
                    $examClass = new ExamClass([
                        'exam_id' => $lockedExam->id,
                        'class_id' => $classId,
                        'grade_scale_id' => $defaultScale->id,
                    ]);
                    $examClass->school_id = $school->id;
                    $examClass->save();

                    $addedClasses[] = $examClass;
                }

                return $addedClasses;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }
    }
}
