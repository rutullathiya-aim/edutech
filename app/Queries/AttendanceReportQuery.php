<?php

namespace App\Queries;

use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\School;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Attendance over a date range: per-section totals and the students below the attendance threshold.
 *
 * @phpstan-type ReportRange array{academic_year: AcademicYear|null, start: string, end: string, was_clamped: bool}
 * @phpstan-type SectionReportRow array{section: Section, session_count: int, present: int, absent: int, late: int, half_day: int, leave: int, percentage: float|null}
 * @phpstan-type StudentReportRow array{enrollment_id: string, student_id: string, student_name: string, initials: string, photo_path: string|null, roll_number: int|null, section_label: string, days_marked: int, present: int, absent: int, late: int, half_day: int, leave: int, percentage: float, guardian_name: string|null, guardian_mobile: string|null}
 */
final readonly class AttendanceReportQuery
{
    public function __construct(
        private AttendanceOverviewQuery $overview,
    ) {}

    /**
     * Clamp a requested range to the academic year it overlaps, preferring the current year.
     *
     * @return ReportRange
     */
    public function resolveRange(string $start, string $end): array
    {
        $academicYear = AcademicYear::query()
            ->where('starts_on', '<=', $end)
            ->where('ends_on', '>=', $start)
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->first();

        if (! $academicYear instanceof AcademicYear) {
            return ['academic_year' => null, 'start' => $start, 'end' => $end, 'was_clamped' => false];
        }

        $effectiveStart = max($start, $academicYear->starts_on->toDateString());
        $effectiveEnd = min($end, $academicYear->ends_on->toDateString());

        return [
            'academic_year' => $academicYear,
            'start' => $effectiveStart,
            'end' => $effectiveEnd,
            'was_clamped' => $effectiveStart !== $start || $effectiveEnd !== $end,
        ];
    }

    /**
     * Total each section's registers over the range in a constant number of queries.
     *
     * @return list<SectionReportRow>
     */
    public function sectionRows(School $school, AcademicYear $academicYear, string $start, string $end, ?string $classTeacherUserId = null): array
    {
        $sections = $this->overview->sections($academicYear, $classTeacherUserId);

        if ($sections->isEmpty()) {
            return [];
        }

        $aggregates = DB::table('attendance_sessions')
            ->where('school_id', $school->id)
            ->where('academic_year_id', $academicYear->id)
            ->whereIn('section_id', $sections->modelKeys())
            ->where('date', '>=', $start)
            ->where('date', '<=', $end)
            ->selectRaw('section_id, COUNT(*) as session_count, COALESCE(SUM(present_count), 0) as present_sum, COALESCE(SUM(absent_count), 0) as absent_sum, COALESCE(SUM(late_count), 0) as late_sum, COALESCE(SUM(half_day_count), 0) as half_day_sum, COALESCE(SUM(leave_count), 0) as leave_sum')
            ->groupBy('section_id')
            ->get()
            ->keyBy('section_id');

        $rows = [];

        foreach ($sections as $section) {
            $stats = $aggregates->get($section->id);
            $present = self::intOf($stats?->present_sum);
            $absent = self::intOf($stats?->absent_sum);
            $late = self::intOf($stats?->late_sum);
            $halfDay = self::intOf($stats?->half_day_sum);
            $leave = self::intOf($stats?->leave_sum);

            $rows[] = [
                'section' => $section,
                'session_count' => self::intOf($stats?->session_count),
                'present' => $present,
                'absent' => $absent,
                'late' => $late,
                'half_day' => $halfDay,
                'leave' => $leave,
                'percentage' => AttendanceStatus::weightedPercentage($present, $absent, $late, $halfDay, $leave),
            ];
        }

        return $rows;
    }

    /**
     * List the students whose weighted attendance over the range is below the threshold, lowest first.
     *
     * The primary guardian's name and mobile are included only when the caller may see student contacts.
     *
     * @return list<StudentReportRow>
     */
    public function studentsBelowThreshold(
        School $school,
        AcademicYear $academicYear,
        string $start,
        string $end,
        ?string $classTeacherUserId,
        bool $withGuardians,
        float $threshold,
    ): array {
        $statusSums = [];

        foreach (AttendanceStatus::cases() as $status) {
            $statusSums[] = "SUM(CASE WHEN ar.status = '{$status->value}' THEN 1 ELSE 0 END) as {$status->value}_count";
        }

        $totals = DB::table('attendance_records as ar')
            ->join('attendance_sessions as ats', static function (JoinClause $join) use ($school): void {
                $join->on('ats.id', '=', 'ar.attendance_session_id')
                    ->where('ats.school_id', '=', $school->id);
            })
            ->where('ar.school_id', $school->id)
            ->where('ats.academic_year_id', $academicYear->id)
            ->where('ar.date', '>=', $start)
            ->where('ar.date', '<=', $end)
            ->when($classTeacherUserId !== null, static function (Builder $builder) use ($school, $classTeacherUserId): void {
                $builder->whereIn('ats.section_id', static function (Builder $sectionQuery) use ($school, $classTeacherUserId): void {
                    $sectionQuery->select('id')
                        ->from('sections')
                        ->where('school_id', $school->id);

                    Section::whereClassTeacher($sectionQuery, $classTeacherUserId);
                });
            })
            ->groupBy('ar.enrollment_id')
            ->selectRaw('ar.enrollment_id, '.implode(', ', $statusSums))
            ->get();

        $belowThreshold = [];

        foreach ($totals as $total) {
            $counts = [
                AttendanceStatus::Present->value => self::intOf($total->present_count ?? 0),
                AttendanceStatus::Absent->value => self::intOf($total->absent_count ?? 0),
                AttendanceStatus::Late->value => self::intOf($total->late_count ?? 0),
                AttendanceStatus::HalfDay->value => self::intOf($total->half_day_count ?? 0),
                AttendanceStatus::Leave->value => self::intOf($total->leave_count ?? 0),
            ];

            $percentage = AttendanceStatus::weightedPercentage(
                $counts[AttendanceStatus::Present->value],
                $counts[AttendanceStatus::Absent->value],
                $counts[AttendanceStatus::Late->value],
                $counts[AttendanceStatus::HalfDay->value],
                $counts[AttendanceStatus::Leave->value],
            );

            if ($percentage !== null && $percentage < $threshold) {
                $belowThreshold[(string) $total->enrollment_id] = ['counts' => $counts, 'percentage' => $percentage];
            }
        }

        if ($belowThreshold === []) {
            return [];
        }

        $detailsQuery = DB::table('enrollments as en')
            ->join('students as st', static function (JoinClause $join) use ($school): void {
                $join->on('st.id', '=', 'en.student_id')
                    ->where('st.school_id', '=', $school->id);
            })
            ->join('sections as sec', static function (JoinClause $join) use ($school): void {
                $join->on('sec.id', '=', 'en.section_id')
                    ->where('sec.school_id', '=', $school->id);
            })
            ->join('classes as cls', 'cls.id', '=', 'sec.class_id')
            ->where('en.school_id', $school->id)
            ->whereIn('en.id', array_keys($belowThreshold));

        $columns = [
            'en.id as enrollment_id',
            'en.student_id as student_id',
            'en.roll_number as roll_number',
            'st.name as student_name',
            'st.photo_path as photo_path',
            'sec.name as section_name',
            'cls.name as class_name',
        ];

        if ($withGuardians) {
            $detailsQuery->leftJoin('student_guardian as sg', static function (JoinClause $join) use ($school): void {
                $join->on('sg.student_id', '=', 'st.id')
                    ->where('sg.school_id', '=', $school->id)
                    ->where('sg.is_primary', '=', true);
            })->leftJoin('guardians as gd', static function (JoinClause $join) use ($school): void {
                $join->on('gd.id', '=', 'sg.guardian_id')
                    ->where('gd.school_id', '=', $school->id);
            });

            $columns[] = 'gd.name as guardian_name';
            $columns[] = 'gd.mobile as guardian_mobile';
        }

        $rows = [];

        foreach ($detailsQuery->get($columns) as $detail) {
            $enrollmentId = (string) $detail->enrollment_id;

            if (isset($rows[$enrollmentId]) || ! isset($belowThreshold[$enrollmentId])) {
                continue;
            }

            $counts = $belowThreshold[$enrollmentId]['counts'];
            $studentName = (string) $detail->student_name;

            $rows[$enrollmentId] = [
                'enrollment_id' => $enrollmentId,
                'student_id' => (string) $detail->student_id,
                'student_name' => $studentName,
                'initials' => Student::initialsFor($studentName),
                'photo_path' => is_string($detail->photo_path) ? $detail->photo_path : null,
                'roll_number' => is_numeric($detail->roll_number) ? (int) $detail->roll_number : null,
                'section_label' => $detail->class_name.' – '.$detail->section_name,
                'days_marked' => array_sum($counts),
                'present' => $counts[AttendanceStatus::Present->value],
                'absent' => $counts[AttendanceStatus::Absent->value],
                'late' => $counts[AttendanceStatus::Late->value],
                'half_day' => $counts[AttendanceStatus::HalfDay->value],
                'leave' => $counts[AttendanceStatus::Leave->value],
                'percentage' => $belowThreshold[$enrollmentId]['percentage'],
                'guardian_name' => $withGuardians && is_string($detail->guardian_name ?? null) ? $detail->guardian_name : null,
                'guardian_mobile' => $withGuardians && is_string($detail->guardian_mobile ?? null) ? $detail->guardian_mobile : null,
            ];
        }

        $rows = array_values($rows);

        usort($rows, static fn (array $first, array $second): int => [$first['percentage'], $first['student_name']] <=> [$second['percentage'], $second['student_name']]);

        return $rows;
    }

    /**
     * Read an integer from a nullable SQL aggregate value.
     */
    private static function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
