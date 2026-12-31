<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Data\PaperResult;
use App\Actions\Exams\Data\SectionResults;
use App\Actions\Exams\Data\StudentResult;
use App\Enums\ExamMarkStatus;
use App\Enums\ExamResultStatus;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\GradeScale;
use App\Models\Section;
use App\Queries\ExamRosterQuery;
use App\Support\CompactDecimal;
use App\Support\ExamMarkCell;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Work out one section's results in an exam from the marks saved, without changing anything.
 *
 * Per paper, absent counts as zero. A part the student is exempt from is left out of both the marks and the maximum,
 * and a paper exempt in every part is left out of the total. A paper with pass marks is failed below them; when the
 * student is exempt from some parts, its pass marks shrink in proportion to the parts written. A part with its own
 * pass marks, such as practical in classes 11-12, fails the paper when the student scores below them in it.
 *
 * Overall, the graded papers are added up and the percentage is graded on the class's scale. The result is Pass unless
 * a paper is failed. A student missing any mark is Incomplete and gets no total. Percentages are rounded to two
 * decimals before grading, so a grade always matches the percentage shown beside it.
 *
 * @phpstan-import-type RosterStudent from ExamRosterQuery
 */
class ResolveSectionResults
{
    public function __construct(
        private ExamRosterQuery $roster,
    ) {}

    /**
     * Load the exam's class for the section and work out every student's results, reading students and marks in at
     * most three queries.
     *
     * @throws ModelNotFoundException<ExamClass>
     */
    public function handle(Exam $exam, Section $section): SectionResults
    {
        $examClass = $this->examClassFor($exam, $section);
        $gradeScale = $examClass->gradeScale;

        $papers = $examClass->papers
            ->sort(static fn (ExamPaper $first, ExamPaper $second): int => strnatcasecmp($first->subject->name, $second->subject->name) ?: strcmp($first->id, $second->id))
            ->values();

        $componentIds = [];

        foreach ($papers as $paper) {
            foreach ($paper->components as $component) {
                $componentIds[] = $component->id;
            }
        }

        $students = $this->roster->students($section, $componentIds);
        $enrollmentIds = array_column($students, 'enrollment_id');
        $marksByEnrollment = $this->roster->marks($section->school_id, $enrollmentIds, $componentIds);

        $studentResults = collect($students)->map(function (array $student) use ($papers, $gradeScale, $marksByEnrollment): StudentResult {
            $paperResults = [];

            foreach ($papers as $paper) {
                $cells = [];

                foreach ($paper->components as $component) {
                    $mark = $marksByEnrollment[$student['enrollment_id']][$component->id] ?? null;

                    $cells[$component->id] = $mark instanceof ExamMark
                        ? ExamMarkCell::fromStored($mark->status, $mark->marks)
                        : ExamMarkCell::BLANK;
                }

                $paperResults[$paper->id] = $this->paperResult($paper, $gradeScale, $cells);
            }

            return $this->studentResult($student, $paperResults, $gradeScale);
        })->values();

        return new SectionResults($examClass, $papers, $studentResults);
    }

    /**
     * Load the exam's class for the section with its grade scale, bands, papers, subjects, and parts.
     *
     * @throws ModelNotFoundException<ExamClass>
     */
    private function examClassFor(Exam $exam, Section $section): ExamClass
    {
        if ($exam->school_id !== $section->school_id || $exam->academic_year_id !== $section->academic_year_id) {
            throw (new ModelNotFoundException)->setModel(ExamClass::class);
        }

        return ExamClass::query()
            ->where('school_id', $exam->school_id)
            ->where('exam_id', $exam->id)
            ->where('class_id', $section->class_id)
            ->with(['gradeScale.bands', 'papers.subject:id,school_id,name', 'papers.components'])
            ->firstOrFail();
    }

    /**
     * Work out one paper's result from its parts as saved.
     *
     * @param  array<string, string>  $cells  Canonical cell per paper part ULID
     */
    private function paperResult(ExamPaper $paper, GradeScale $gradeScale, array $cells): PaperResult
    {
        $obtainedHundredths = 0;
        $maxMarks = 0;
        $isAbsent = true;
        $isBelowPartPassMarks = false;

        foreach ($paper->components as $component) {
            $cell = $cells[$component->id] ?? ExamMarkCell::BLANK;
            $status = ExamMarkCell::status($cell);

            if ($status === null) {
                return new PaperResult($cells, false, false, false, 0, 0, null, null, false);
            }

            if ($status === ExamMarkStatus::Exempt) {
                continue;
            }

            $maxMarks += $component->max_marks;
            $partHundredths = 0;

            if ($status === ExamMarkStatus::Present) {
                $partHundredths = (int) round((float) $cell * 100);
                $obtainedHundredths += $partHundredths;
                $isAbsent = false;
            }

            if ($component->pass_marks !== null && $partHundredths < $component->pass_marks * 100) {
                $isBelowPartPassMarks = true;
            }
        }

        if ($maxMarks === 0) {
            return new PaperResult($cells, true, true, false, 0, 0, null, null, false);
        }

        $percent = round($obtainedHundredths / $maxMarks, 2);

        // Below pass when obtained / parts written < pass marks / full maximum, compared in whole numbers.
        $isBelowPassMarks = $isBelowPartPassMarks || (
            $paper->pass_marks !== null
            && $obtainedHundredths * $paper->maxMarks() < $paper->pass_marks * 100 * $maxMarks
        );

        return new PaperResult(
            cells: $cells,
            isComplete: true,
            isExempt: false,
            isAbsent: $isAbsent,
            obtainedHundredths: $obtainedHundredths,
            maxMarks: $maxMarks,
            percent: CompactDecimal::format($percent),
            grade: $gradeScale->gradeFor($percent),
            isBelowPassMarks: $isBelowPassMarks,
        );
    }

    /**
     * Work out a student's total, percentage, grade, and result from their paper results.
     *
     * @param  RosterStudent  $student
     * @param  array<string, PaperResult>  $paperResults
     */
    private function studentResult(array $student, array $paperResults, GradeScale $gradeScale): StudentResult
    {
        $isComplete = true;
        $isFailed = false;
        $obtainedHundredths = 0;
        $maxMarks = 0;

        foreach ($paperResults as $paperResult) {
            if (! $paperResult->isComplete) {
                $isComplete = false;

                continue;
            }

            if ($paperResult->isGraded()) {
                $obtainedHundredths += $paperResult->obtainedHundredths;
                $maxMarks += $paperResult->maxMarks;
                $isFailed = $isFailed || $paperResult->isBelowPassMarks;
            }
        }

        $totalObtained = null;
        $totalMaxMarks = null;
        $percent = null;
        $grade = null;
        $status = null;

        if (! $isComplete) {
            $status = ExamResultStatus::Incomplete;
        } elseif ($maxMarks > 0) {
            $percentValue = round($obtainedHundredths / $maxMarks, 2);

            $totalObtained = CompactDecimal::format($obtainedHundredths / 100);
            $totalMaxMarks = $maxMarks;
            $percent = CompactDecimal::format($percentValue);
            $grade = $gradeScale->gradeFor($percentValue);
            $status = $isFailed ? ExamResultStatus::Fail : ExamResultStatus::Pass;
        }

        return new StudentResult(
            enrollmentId: $student['enrollment_id'],
            rollNumber: $student['roll_number'],
            studentName: $student['student_name'],
            hasLeft: $student['has_left'],
            papers: $paperResults,
            totalObtained: $totalObtained,
            totalMaxMarks: $totalMaxMarks,
            percent: $percent,
            grade: $grade,
            status: $status,
            photoPath: $student['photo_path'],
        );
    }
}
