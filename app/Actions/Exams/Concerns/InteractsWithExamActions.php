<?php

namespace App\Actions\Exams\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\GradeScale;
use App\Models\Scopes\SchoolScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Shared locking, state checks, and constraint translation for exam setup actions.
 *
 * Lock order: academic_year (shared) -> exam -> exam_class -> exam_paper -> grade_scale (shared).
 * The shared year lock keeps the year's dates and closed state fixed while exam setup changes, without
 * serializing exam writes against each other.
 */
trait InteractsWithExamActions
{
    use InteractsWithTenantActions;

    /**
     * Message shown when exam setup is changed in a closed academic year.
     */
    public const string CLOSED_YEAR_MESSAGE = 'Exams in a closed academic year cannot be changed.';

    /**
     * Message shown when a locked exam's setup is changed.
     */
    public const string LOCKED_EXAM_MESSAGE = 'This exam is locked. Unlock it to change its setup.';

    /**
     * Message shown when the exam changed in another session since the page loaded it.
     */
    public const string STALE_EXAM_MESSAGE = 'This exam was changed in another session. Reload it and try again.';

    /**
     * Lock one of the school's academic years for share.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    protected function lockExamYear(string $schoolId, string $academicYearId): AcademicYear
    {
        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($academicYearId)
            ->sharedLock()
            ->firstOrFail();
    }

    /**
     * Lock one of the school's exams for update.
     *
     * @throws ModelNotFoundException<Exam>
     */
    protected function lockExam(string $schoolId, string $examId): Exam
    {
        return Exam::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($examId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock the exam's year for share and the exam for update, in canonical order, checking the year still holds it.
     *
     * @return array{year: AcademicYear, exam: Exam}
     *
     * @throws ModelNotFoundException<Exam>
     */
    protected function lockYearAndExam(string $schoolId, Exam $exam): array
    {
        $lockedYear = $this->lockExamYear($schoolId, $exam->academic_year_id);
        $lockedExam = $this->lockExam($schoolId, $exam->id);

        if ($lockedExam->academic_year_id !== $lockedYear->id) {
            throw (new ModelNotFoundException)->setModel(Exam::class, [$exam->id]);
        }

        $lockedExam->setRelation('academicYear', $lockedYear);

        return ['year' => $lockedYear, 'exam' => $lockedExam];
    }

    /**
     * Lock one of the exam's classes for update.
     *
     * @throws ModelNotFoundException<ExamClass>
     */
    protected function lockExamClass(string $schoolId, string $examId, string $examClassId): ExamClass
    {
        return ExamClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('exam_id', $examId)
            ->whereKey($examClassId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock one of the school's grade scales for share, so it cannot be deleted while an exam class starts using it.
     *
     * @throws ModelNotFoundException<GradeScale>
     */
    protected function lockGradeScaleForShare(string $schoolId, string $gradeScaleId): GradeScale
    {
        return GradeScale::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($gradeScaleId)
            ->sharedLock()
            ->firstOrFail();
    }

    /**
     * Lock the grade scales the exam's classes use for share, in ID order.
     *
     * Holding the exam for update keeps its classes on these scales meanwhile, so a scale edit cannot slip in while the
     * exam becomes final: the edit either finishes first or finds the exam locked.
     */
    protected function lockGradeScalesOfExam(string $schoolId, string $examId): void
    {
        GradeScale::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereIn('id', ExamClass::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->select('grade_scale_id')
                ->where('school_id', $schoolId)
                ->where('exam_id', $examId))
            ->orderBy('id')
            ->sharedLock()
            ->get(['id']);
    }

    /**
     * Lock the school's default grade scale for share, or fail with a message pointing to the Grade scales tab.
     *
     * @throws ValidationException
     */
    protected function lockDefaultGradeScale(string $schoolId, string $errorKey): GradeScale
    {
        $defaultScale = GradeScale::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('is_default', true)
            ->sharedLock()
            ->first();

        if (! $defaultScale instanceof GradeScale) {
            throw ValidationException::withMessages([
                $errorKey => __('Add a grade scale on the Grade scales tab first.'),
            ]);
        }

        return $defaultScale;
    }

    /**
     * Reject changes to exams of a closed academic year.
     *
     * @throws ValidationException
     */
    protected function ensureYearOpen(AcademicYear $academicYear): void
    {
        if ($academicYear->isClosed()) {
            throw ValidationException::withMessages([
                'academic_year_id' => __(self::CLOSED_YEAR_MESSAGE),
            ]);
        }
    }

    /**
     * Reject setup changes to a locked exam.
     *
     * @throws ValidationException
     */
    protected function ensureExamUnlocked(Exam $exam): void
    {
        if ($exam->isLocked()) {
            throw ValidationException::withMessages([
                'exam' => __(self::LOCKED_EXAM_MESSAGE),
            ]);
        }
    }

    /**
     * Reject a stale change when another session already changed the exam.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedExamVersion(Exam $lockedExam, mixed $expectedVersion): void
    {
        if (! is_string($expectedVersion) || ! hash_equals($lockedExam->versionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                'exam' => __(self::STALE_EXAM_MESSAGE),
            ]);
        }
    }

    /**
     * Determine whether any marks were entered for the given papers.
     *
     * @param  list<string>  $paperIds
     */
    protected function papersHaveMarks(string $schoolId, array $paperIds): bool
    {
        if ($paperIds === []) {
            return false;
        }

        return ExamMark::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereIn('exam_paper_component_id', static fn ($query) => $query
                ->select('id')
                ->from('exam_paper_components')
                ->where('school_id', $schoolId)
                ->whereIn('exam_paper_id', $paperIds))
            ->exists();
    }

    /**
     * Get the IDs of an exam's papers, optionally only those of one exam class.
     *
     * @return list<string>
     */
    protected function paperIdsOf(string $schoolId, string $examId, ?string $examClassId = null): array
    {
        $paperIds = [];

        $papers = ExamPaper::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('exam_id', $examId)
            ->when($examClassId !== null, static fn ($query) => $query->where('exam_class_id', $examClassId))
            ->get(['id']);

        foreach ($papers as $paper) {
            $paperIds[] = $paper->id;
        }

        return $paperIds;
    }

    /**
     * Translate database unique-key conflicts into user-facing validation errors.
     */
    protected function translateUniqueConstraintViolation(UniqueConstraintViolationException $exception): ValidationException
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'exam_classes_exam_class_unique')) {
            return ValidationException::withMessages([
                'class_ids' => __('One of these classes was added to the exam at the same time. Reload and try again.'),
            ]);
        }

        if (str_contains($message, 'exam_papers_class_subject_unique')) {
            return ValidationException::withMessages([
                'subject_id' => __('This class already has a paper for this subject.'),
            ]);
        }

        if (str_contains($message, 'epc_paper_name_unique')) {
            return ValidationException::withMessages([
                'components' => __('Each part of a paper needs a different name.'),
            ]);
        }

        return ValidationException::withMessages([
            'name' => __('Another exam in this academic year already has this name.'),
        ]);
    }
}
