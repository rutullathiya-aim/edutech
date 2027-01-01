<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Actions\Exams\Concerns\ValidatesExamPayload;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamPaper;
use App\Models\ExamPaperComponent;
use App\Models\GradeScale;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create an exam in an open academic year with the classes it covers, optionally copying papers from another exam.
 *
 * Each class starts with the school's default grade scale. When copying, a class that is also in the source exam
 * takes that exam's grade scale and its papers for active scholastic subjects, with their parts and pass marks but
 * no dates.
 *
 * @phpstan-import-type ExamInput from ValidatesExamPayload
 */
class CreateExam
{
    use InteractsWithExamActions, ValidatesExamPayload;

    /**
     * Authorize, lock the year, validate, and create the exam with its classes and any copied papers.
     *
     * @param  ExamInput  $input
     *
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): Exam
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Exam::class);

        $academicYearId = $input['academic_year_id'] ?? null;
        $copyFromExamId = $input['copy_from_exam_id'] ?? null;

        if (! is_string($academicYearId) || ! Str::isUlid($academicYearId)) {
            throw ValidationException::withMessages([
                'academic_year_id' => __('Select an academic year.'),
            ]);
        }

        if ($copyFromExamId !== null && $copyFromExamId !== '' && (! is_string($copyFromExamId) || ! Str::isUlid($copyFromExamId))) {
            throw ValidationException::withMessages([
                'copy_from_exam_id' => __('Select an exam to copy from the list.'),
            ]);
        }

        $copyFromExamId = is_string($copyFromExamId) && $copyFromExamId !== '' ? $copyFromExamId : null;

        try {
            $exam = $this->transactionWithBackoff(function () use ($actor, $school, $input, $academicYearId, $copyFromExamId): Exam {
                try {
                    $lockedYear = $this->lockExamYear($school->id, $academicYearId);
                } catch (ModelNotFoundException) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => __('Select an academic year.'),
                    ]);
                }

                $this->authorizeLockedActor($actor, $school->id, 'create', Exam::class);
                $this->ensureYearOpen($lockedYear);

                $details = $this->validateExamDetails($input, $school->id, $lockedYear->id);
                $classIds = $this->validateExamClassIds($input['class_ids'] ?? null, $school->id, $lockedYear->id);
                $sourceClasses = $copyFromExamId !== null ? $this->sourceExamClasses($school->id, $copyFromExamId) : [];
                $defaultScale = $this->lockDefaultGradeScale($school->id, 'class_ids');

                $exam = new Exam([
                    'academic_year_id' => $lockedYear->id,
                    'name' => $details['name'],
                    'term' => $details['term'],
                ]);
                $exam->school_id = $school->id;

                $this->withoutModelLogging($exam, static function () use ($exam): void {
                    $exam->save();
                });

                $copiedPaperCount = 0;

                foreach ($classIds as $classId) {
                    $sourceClass = $sourceClasses[$classId] ?? null;
                    $gradeScale = $sourceClass instanceof ExamClass
                        ? $this->lockGradeScaleForShare($school->id, $sourceClass->grade_scale_id)
                        : $defaultScale;

                    $examClass = $this->createExamClass($exam, $classId, $gradeScale);

                    if ($sourceClass instanceof ExamClass) {
                        $copiedPaperCount += $this->copyPapers($exam, $examClass, $sourceClass);
                    }
                }

                activity('exam')
                    ->causedBy($actor)
                    ->performedOn($exam)
                    ->event('created')
                    ->withProperties([
                        'attributes' => [
                            'name' => $exam->name,
                            'term' => $exam->term?->value,
                            'academic_year_id' => $exam->academic_year_id,
                        ],
                        'class_ids' => $classIds,
                        'copied_from_exam_id' => $copyFromExamId,
                        'copied_paper_count' => $copiedPaperCount,
                    ])
                    ->log('created');

                return $exam;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $exam->refresh();
    }

    /**
     * Load the source exam's classes, keyed by class ID, with their papers, parts, and subjects.
     *
     * @return array<string, ExamClass>
     *
     * @throws ValidationException
     */
    private function sourceExamClasses(string $schoolId, string $sourceExamId): array
    {
        $sourceExam = Exam::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($sourceExamId)
            ->with([
                'examClasses' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class),
                'examClasses.papers' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class),
                'examClasses.papers.subject' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class),
                'examClasses.papers.components' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class),
            ])
            ->first();

        if (! $sourceExam instanceof Exam) {
            throw ValidationException::withMessages([
                'copy_from_exam_id' => __('Select an exam to copy from the list.'),
            ]);
        }

        $classes = [];

        foreach ($sourceExam->examClasses as $examClass) {
            $classes[$examClass->class_id] = $examClass;
        }

        return $classes;
    }

    /**
     * Add a class to the new exam, graded on the given scale.
     */
    private function createExamClass(Exam $exam, string $classId, GradeScale $gradeScale): ExamClass
    {
        $examClass = new ExamClass([
            'exam_id' => $exam->id,
            'class_id' => $classId,
            'grade_scale_id' => $gradeScale->id,
        ]);
        $examClass->school_id = $exam->school_id;

        $this->withoutModelLogging($examClass, static function () use ($examClass): void {
            $examClass->save();
        });

        return $examClass;
    }

    /**
     * Copy the source class's papers for active scholastic subjects, with their parts and pass marks but no dates.
     */
    private function copyPapers(Exam $exam, ExamClass $examClass, ExamClass $sourceClass): int
    {
        $copiedCount = 0;

        foreach ($sourceClass->papers as $sourcePaper) {
            if ($sourcePaper->subject->status !== SubjectStatus::Active || $sourcePaper->subject->kind !== SubjectKind::Scholastic) {
                continue;
            }

            $paper = new ExamPaper([
                'academic_year_id' => $exam->academic_year_id,
                'exam_id' => $exam->id,
                'exam_class_id' => $examClass->id,
                'subject_id' => $sourcePaper->subject_id,
                'exam_date' => null,
                'pass_marks' => $sourcePaper->pass_marks,
            ]);
            $paper->school_id = $exam->school_id;

            $this->withoutModelLogging($paper, static function () use ($paper): void {
                $paper->save();
            });

            foreach ($sourcePaper->components as $sourceComponent) {
                $component = new ExamPaperComponent([
                    'exam_paper_id' => $paper->id,
                    'name' => $sourceComponent->name,
                    'max_marks' => $sourceComponent->max_marks,
                    'pass_marks' => $sourceComponent->pass_marks,
                    'sort_order' => $sourceComponent->sort_order,
                ]);
                $component->school_id = $exam->school_id;
                $component->save();
            }

            $copiedCount++;
        }

        return $copiedCount;
    }
}
