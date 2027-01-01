<?php

namespace App\Queries;

use App\Enums\EnrollmentStatus;
use App\Models\ExamMark;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Read who is on a section's exam sheet and the marks they have saved in a set of paper parts.
 *
 * A sheet lists the section's students who have not left, plus any who left after marks were entered for them in
 * those parts, in roll number order with unnumbered students last. The marks grid, the results page, and the results
 * download all read their students here, so they always agree on who is listed.
 *
 * Known pilot limitation: enrollments change section in place without history, so a student moved to another section
 * takes their marks along to the new section's sheet.
 *
 * @phpstan-type RosterStudent array{enrollment_id: string, roll_number: int|null, student_name: string, has_left: bool, photo_path: string|null}
 */
class ExamRosterQuery
{
    /**
     * Get the students on the section's sheet for the given paper parts, in one query.
     *
     * @param  list<string>  $componentIds
     * @return list<RosterStudent>
     */
    public function students(Section $section, array $componentIds): array
    {
        $schoolId = $section->school_id;

        $rows = DB::table('enrollments')
            ->join('students', static function (JoinClause $join) use ($schoolId): void {
                $join->on('students.id', '=', 'enrollments.student_id')
                    ->where('students.school_id', '=', $schoolId);
            })
            ->where('enrollments.school_id', '=', $schoolId)
            ->where('enrollments.section_id', '=', $section->id)
            ->where(static function (Builder $query) use ($schoolId, $componentIds): void {
                $query->where('enrollments.status', '<>', EnrollmentStatus::Left->value);

                if ($componentIds !== []) {
                    $query->orWhereExists(static function (Builder $marks) use ($schoolId, $componentIds): void {
                        $marks->selectRaw('1')
                            ->from('exam_marks')
                            ->where('exam_marks.school_id', '=', $schoolId)
                            ->whereColumn('exam_marks.enrollment_id', 'enrollments.id')
                            ->whereIn('exam_marks.exam_paper_component_id', $componentIds);
                    });
                }
            })
            ->orderByRaw('CASE WHEN enrollments.roll_number IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('enrollments.roll_number')
            ->orderBy('students.name')
            ->orderBy('enrollments.id')
            ->get([
                'enrollments.id as enrollment_id',
                'enrollments.roll_number as roll_number',
                'enrollments.status as enrollment_status',
                'students.name as student_name',
                'students.photo_path as photo_path',
            ]);

        $students = [];

        foreach ($rows as $row) {
            $students[] = [
                'enrollment_id' => (string) $row->enrollment_id,
                'roll_number' => is_numeric($row->roll_number) ? (int) $row->roll_number : null,
                'student_name' => (string) $row->student_name,
                'has_left' => $row->enrollment_status === EnrollmentStatus::Left->value,
                'photo_path' => is_string($row->photo_path) ? $row->photo_path : null,
            ];
        }

        return $students;
    }

    /**
     * Get the saved marks of the given students in the given paper parts, in one query.
     *
     * @param  list<string>  $enrollmentIds
     * @param  list<string>  $componentIds
     * @return array<string, array<string, ExamMark>> Enrollment ULID => paper part ULID => saved mark
     */
    public function marks(string $schoolId, array $enrollmentIds, array $componentIds): array
    {
        if ($enrollmentIds === [] || $componentIds === []) {
            return [];
        }

        $marksByEnrollment = [];

        $marks = ExamMark::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereIn('exam_paper_component_id', $componentIds)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->get(['id', 'enrollment_id', 'exam_paper_component_id', 'status', 'marks']);

        foreach ($marks as $mark) {
            $marksByEnrollment[$mark->enrollment_id][$mark->exam_paper_component_id] = $mark;
        }

        return $marksByEnrollment;
    }
}
