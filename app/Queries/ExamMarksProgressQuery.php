<?php

namespace App\Queries;

use App\Enums\EnrollmentStatus;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Count how far marks entry has got for pairs of sections and papers, in three queries however many pairs there are.
 *
 * A student counts as entered once every part of the paper has marks, an absence, or an exemption. The students on a
 * sheet are those who have not left, plus any who left after marks were entered for them, as on the marks grid.
 */
class ExamMarksProgressQuery
{
    /**
     * Count entered and listed students for each section and paper pair.
     *
     * @param  list<array{section_id: string, paper_id: string}>  $pairs
     * @return array<string, array<string, array{entered: int, total: int}>> Section ULID => paper ULID => counts
     */
    public function forPairs(string $schoolId, array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }

        $sectionIds = array_values(array_unique(array_column($pairs, 'section_id')));
        $paperIds = array_values(array_unique(array_column($pairs, 'paper_id')));

        $listedCounts = $this->listedStudentCounts($schoolId, $sectionIds);
        $markedCounts = $this->markedStudentCounts($schoolId, $sectionIds, $paperIds);

        $progress = [];

        foreach ($pairs as $pair) {
            $marked = $markedCounts[$pair['section_id']][$pair['paper_id']] ?? ['entered' => 0, 'left' => 0];

            $progress[$pair['section_id']][$pair['paper_id']] = [
                'entered' => $marked['entered'],
                'total' => ($listedCounts[$pair['section_id']] ?? 0) + $marked['left'],
            ];
        }

        return $progress;
    }

    /**
     * Count each section's students who have not left.
     *
     * @param  list<string>  $sectionIds
     * @return array<string, int>
     */
    private function listedStudentCounts(string $schoolId, array $sectionIds): array
    {
        $counts = [];

        $rows = DB::table('enrollments')
            ->where('school_id', $schoolId)
            ->whereIn('section_id', $sectionIds)
            ->where('status', '<>', EnrollmentStatus::Left->value)
            ->groupBy('section_id')
            ->get(['section_id', DB::raw('COUNT(*) AS student_count')]);

        foreach ($rows as $row) {
            $counts[(string) $row->section_id] = (int) $row->student_count;
        }

        return $counts;
    }

    /**
     * Count, per section and paper, the students with every part filled in and the students who left but have marks.
     *
     * @param  list<string>  $sectionIds
     * @param  list<string>  $paperIds
     * @return array<string, array<string, array{entered: int, left: int}>>
     */
    private function markedStudentCounts(string $schoolId, array $sectionIds, array $paperIds): array
    {
        $marksPerStudent = DB::table('exam_marks')
            ->join('exam_paper_components', static function (JoinClause $join) use ($schoolId): void {
                $join->on('exam_paper_components.id', '=', 'exam_marks.exam_paper_component_id')
                    ->where('exam_paper_components.school_id', '=', $schoolId);
            })
            ->join('enrollments', static function (JoinClause $join) use ($schoolId): void {
                $join->on('enrollments.id', '=', 'exam_marks.enrollment_id')
                    ->where('enrollments.school_id', '=', $schoolId);
            })
            ->where('exam_marks.school_id', $schoolId)
            ->whereIn('exam_paper_components.exam_paper_id', $paperIds)
            ->whereIn('enrollments.section_id', $sectionIds)
            ->groupBy('enrollments.section_id', 'exam_paper_components.exam_paper_id', 'enrollments.id', 'enrollments.status')
            ->select(['enrollments.section_id', 'exam_paper_components.exam_paper_id', 'enrollments.status'])
            ->selectRaw('COUNT(*) AS mark_count');

        $partsPerPaper = DB::table('exam_paper_components')
            ->where('school_id', $schoolId)
            ->whereIn('exam_paper_id', $paperIds)
            ->groupBy('exam_paper_id')
            ->select('exam_paper_id')
            ->selectRaw('COUNT(*) AS part_count');

        $rows = DB::query()
            ->fromSub($marksPerStudent, 'marks_per_student')
            ->joinSub($partsPerPaper, 'parts_per_paper', 'parts_per_paper.exam_paper_id', '=', 'marks_per_student.exam_paper_id')
            ->groupBy('marks_per_student.section_id', 'marks_per_student.exam_paper_id')
            ->select(['marks_per_student.section_id', 'marks_per_student.exam_paper_id'])
            ->selectRaw('SUM(CASE WHEN marks_per_student.mark_count >= parts_per_paper.part_count THEN 1 ELSE 0 END) AS entered_count')
            ->selectRaw('SUM(CASE WHEN marks_per_student.status = ? THEN 1 ELSE 0 END) AS left_count', [EnrollmentStatus::Left->value])
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            /** @var stdClass $row */
            $counts[(string) $row->section_id][(string) $row->exam_paper_id] = [
                'entered' => (int) $row->entered_count,
                'left' => (int) $row->left_count,
            ];
        }

        return $counts;
    }
}
