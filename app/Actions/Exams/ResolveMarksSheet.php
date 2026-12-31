<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Data\MarksSheet;
use App\Actions\Exams\Data\MarksSheetRow;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\Section;
use App\Queries\ExamRosterQuery;
use App\Support\ExamMarkCell;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Resolve one section's marks sheet for one paper in at most two queries: who is on the sheet, and what each part holds.
 *
 * Who is listed follows ExamRosterQuery: the section's students who have not left, plus any who left after marks
 * were entered for them in this paper, in roll number order.
 */
class ResolveMarksSheet
{
    public function __construct(
        private ExamRosterQuery $roster,
    ) {}

    /**
     * Resolve the sheet without changing anything, reading the parts already loaded on the paper.
     *
     * @throws ModelNotFoundException<ExamPaper>
     */
    public function handle(Section $section, ExamPaper $paper): MarksSheet
    {
        if ($paper->school_id !== $section->school_id) {
            throw (new ModelNotFoundException)->setModel(ExamPaper::class, [$paper->id]);
        }

        $componentIds = [];

        foreach ($paper->components as $component) {
            $componentIds[] = $component->id;
        }

        $students = $this->roster->students($section, $componentIds);
        $marksByEnrollment = $this->roster->marks($section->school_id, array_column($students, 'enrollment_id'), $componentIds);

        $rows = collect($students)->map(static function (array $student) use ($componentIds, $marksByEnrollment): MarksSheetRow {
            $cells = [];
            $markIds = [];

            foreach ($componentIds as $componentId) {
                $mark = $marksByEnrollment[$student['enrollment_id']][$componentId] ?? null;

                if (! $mark instanceof ExamMark) {
                    $cells[$componentId] = ExamMarkCell::BLANK;

                    continue;
                }

                $cells[$componentId] = ExamMarkCell::fromStored($mark->status, $mark->marks);
                $markIds[$componentId] = $mark->id;
            }

            return new MarksSheetRow(
                enrollmentId: $student['enrollment_id'],
                rollNumber: $student['roll_number'],
                studentName: $student['student_name'],
                hasLeft: $student['has_left'],
                cells: $cells,
                markIds: $markIds,
                photoPath: $student['photo_path'],
            );
        })->values();

        return new MarksSheet($rows);
    }
}
