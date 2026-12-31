<?php

namespace App\Queries;

use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\School;
use App\Models\Section;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * One day of attendance across a school's sections, shared by the attendance screens and the dashboards.
 *
 * @phpstan-type DayContext array{academic_year: AcademicYear|null, holiday_name: string|null, non_working_label: string|null}
 * @phpstan-type SectionRow array{section: Section, session: AttendanceSession|null, student_count: int, percentage: float|null, non_working_reason: string|null}
 * @phpstan-type DaySummary array{total_sections: int, marked_sections: int, unmarked_sections: int, empty_sections: int, off_sections: int, expected_sections: int, present: int, absent: int, late: int, half_day: int, leave: int, marked_students: int, percentage: float|null}
 * @phpstan-type AbsenteeRow array{enrollment_id: string, student_id: string, student_name: string, initials: string, photo_path: string|null, roll_number: int|null, section_id: string, section_label: string, status: AttendanceStatus, remark: string|null, absent_streak: int, guardian_name: string|null, guardian_mobile: string|null}
 */
final readonly class AttendanceOverviewQuery
{
    /**
     * How far back the consecutive-absence count looks.
     */
    private const int STREAK_LOOKBACK_DAYS = 45;

    public function __construct(
        private SchoolCalendarQuery $calendar,
    ) {}

    /**
     * Resolve the academic year covering a date, plus the holiday or weekly off that makes it a non-working day.
     *
     * A caller that has already loaded the school's current year can pass it; it is used without a lookup when it covers the date.
     *
     * @return DayContext
     */
    public function dayContext(School $school, string $date, ?AcademicYear $currentAcademicYear = null): array
    {
        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        if (! $parsedDate instanceof CarbonImmutable) {
            return ['academic_year' => null, 'holiday_name' => null, 'non_working_label' => null];
        }

        $currentYearCoversDate = $currentAcademicYear instanceof AcademicYear
            && $currentAcademicYear->starts_on->toDateString() <= $date
            && $currentAcademicYear->ends_on->toDateString() >= $date;

        $academicYear = $currentYearCoversDate
            ? $currentAcademicYear
            : AcademicYear::query()
                ->where('starts_on', '<=', $date)
                ->where('ends_on', '>=', $date)
                ->orderByDesc('is_current')
                ->orderByDesc('starts_on')
                ->first();

        $calendar = $this->calendar->forDate($school, $parsedDate);

        return [
            'academic_year' => $academicYear,
            'holiday_name' => $calendar->holidayName($date),
            'non_working_label' => $calendar->nonWorkingReason($date),
        ];
    }

    /**
     * Load the year's sections in class order with their class and class teacher, optionally only the sections one teacher is class teacher of.
     *
     * @return Collection<int, Section>
     */
    public function sections(AcademicYear $academicYear, ?string $classTeacherUserId = null): Collection
    {
        return Section::query()
            ->join('classes', 'classes.id', '=', 'sections.class_id')
            ->where('sections.academic_year_id', $academicYear->id)
            ->when($classTeacherUserId !== null, static function ($query) use ($classTeacherUserId): void {
                $query->forClassTeacher($classTeacherUserId);
            })
            ->select('sections.*')
            ->with(['schoolClass:id,name,sort_order', 'classTeacher:id,name,avatar_path'])
            ->orderBy('classes.sort_order')
            ->orderBy('classes.name')
            ->orderBy('sections.name')
            ->get();
    }

    /**
     * Load each section of the year with its session on the date and the number of students enrolled that day.
     *
     * Uses a constant number of queries. A class teacher ID limits the rows to that teacher's sections.
     *
     * @return list<SectionRow>
     */
    public function sectionRows(School $school, AcademicYear $academicYear, string $date, ?string $classTeacherUserId = null): array
    {
        $sections = $this->sections($academicYear, $classTeacherUserId);

        if ($sections->isEmpty()) {
            return [];
        }

        $sectionIds = $sections->modelKeys();

        $sessionsBySection = AttendanceSession::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('date', $date)
            ->whereIn('section_id', $sectionIds)
            ->with(['takenBy:id,name', 'updatedBy:id,name'])
            ->get()
            ->keyBy('section_id');

        $countsBySection = $this->activeEnrollmentQuery($school, $date)
            ->where('academic_year_id', $academicYear->id)
            ->whereIn('section_id', $sectionIds)
            ->selectRaw('section_id, COUNT(*) as student_count')
            ->groupBy('section_id')
            ->pluck('student_count', 'section_id');

        $calendar = $this->calendar->forRange($school, $date, $date);
        $rows = [];

        foreach ($sections as $section) {
            /** @var AttendanceSession|null $session */
            $session = $sessionsBySection->get($section->id);
            $rawCount = $countsBySection->get($section->id);

            $rows[] = [
                'section' => $section,
                'session' => $session,
                'student_count' => is_numeric($rawCount) ? (int) $rawCount : 0,
                'non_working_reason' => $calendar->nonWorkingReason($date),
                'percentage' => $session instanceof AttendanceSession
                    ? AttendanceStatus::weightedPercentage(
                        $session->present_count,
                        $session->absent_count,
                        $session->late_count,
                        $session->half_day_count,
                        $session->leave_count,
                    )
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * Total the day's registers. A section with no students and no register counts as empty, and one whose class has
     * the day off counts as off, never as unmarked; neither is expected to have a register.
     *
     * @param  list<SectionRow>  $rows
     * @return DaySummary
     */
    public function summarize(array $rows): array
    {
        $summary = [
            'total_sections' => count($rows),
            'marked_sections' => 0,
            'unmarked_sections' => 0,
            'empty_sections' => 0,
            'off_sections' => 0,
            'expected_sections' => 0,
            'present' => 0,
            'absent' => 0,
            'late' => 0,
            'half_day' => 0,
            'leave' => 0,
            'marked_students' => 0,
            'percentage' => null,
        ];

        foreach ($rows as $row) {
            $session = $row['session'];

            if (! $session instanceof AttendanceSession) {
                match (true) {
                    $row['student_count'] === 0 => $summary['empty_sections']++,
                    $row['non_working_reason'] !== null => $summary['off_sections']++,
                    default => $summary['unmarked_sections']++,
                };

                continue;
            }

            $summary['marked_sections']++;
            $summary['present'] += $session->present_count;
            $summary['absent'] += $session->absent_count;
            $summary['late'] += $session->late_count;
            $summary['half_day'] += $session->half_day_count;
            $summary['leave'] += $session->leave_count;
        }

        $summary['expected_sections'] = $summary['marked_sections'] + $summary['unmarked_sections'];
        $summary['marked_students'] = $summary['present'] + $summary['absent'] + $summary['late'] + $summary['half_day'] + $summary['leave'];
        $summary['percentage'] = AttendanceStatus::weightedPercentage(
            $summary['present'],
            $summary['absent'],
            $summary['late'],
            $summary['half_day'],
            $summary['leave'],
        );

        return $summary;
    }

    /**
     * List the students who were not fully present on a date, with their consecutive-absence count.
     *
     * The primary guardian's name and mobile are included only when the caller may see student contacts.
     *
     * @return list<AbsenteeRow>
     */
    public function absentees(
        School $school,
        AcademicYear $academicYear,
        string $date,
        ?string $classTeacherUserId,
        bool $withGuardians,
    ): array {
        $query = DB::table('attendance_records as ar')
            ->join('attendance_sessions as ats', static function (JoinClause $join) use ($school): void {
                $join->on('ats.id', '=', 'ar.attendance_session_id')
                    ->where('ats.school_id', '=', $school->id);
            })
            ->join('sections as sec', static function (JoinClause $join) use ($school): void {
                $join->on('sec.id', '=', 'ats.section_id')
                    ->where('sec.school_id', '=', $school->id);
            })
            ->join('classes as cls', 'cls.id', '=', 'sec.class_id')
            ->join('enrollments as en', static function (JoinClause $join) use ($school): void {
                $join->on('en.id', '=', 'ar.enrollment_id')
                    ->where('en.school_id', '=', $school->id);
            })
            ->join('students as st', static function (JoinClause $join) use ($school): void {
                $join->on('st.id', '=', 'en.student_id')
                    ->where('st.school_id', '=', $school->id);
            })
            ->where('ar.school_id', $school->id)
            ->where('ar.date', $date)
            ->where('ats.academic_year_id', $academicYear->id)
            ->where('ar.status', '!=', AttendanceStatus::Present->value)
            ->when($classTeacherUserId !== null, static function (Builder $builder) use ($classTeacherUserId): void {
                Section::whereClassTeacher($builder, $classTeacherUserId, 'sec');
            });

        $columns = [
            'ar.enrollment_id as enrollment_id',
            'ar.status as status',
            'ar.remark as remark',
            'en.student_id as student_id',
            'en.roll_number as roll_number',
            'st.name as student_name',
            'st.photo_path as photo_path',
            'sec.id as section_id',
            'sec.name as section_name',
            'cls.name as class_name',
        ];

        if ($withGuardians) {
            $query->leftJoin('student_guardian as sg', static function (JoinClause $join) use ($school): void {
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

        $records = $query
            ->orderBy('cls.sort_order')
            ->orderBy('cls.name')
            ->orderBy('sec.name')
            ->orderByRaw('CASE WHEN en.roll_number IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('en.roll_number')
            ->orderBy('st.name')
            ->get($columns);

        $absentStreaks = $this->absentStreaks($school, $date, array_values($records
            ->where('status', AttendanceStatus::Absent->value)
            ->pluck('enrollment_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all()));

        $rows = [];

        foreach ($records as $record) {
            $enrollmentId = (string) $record->enrollment_id;
            $status = AttendanceStatus::tryFrom((string) $record->status);

            if (isset($rows[$enrollmentId]) || ! $status instanceof AttendanceStatus) {
                continue;
            }

            $studentName = (string) $record->student_name;

            $rows[$enrollmentId] = [
                'enrollment_id' => $enrollmentId,
                'student_id' => (string) $record->student_id,
                'student_name' => $studentName,
                'initials' => Student::initialsFor($studentName),
                'photo_path' => is_string($record->photo_path) ? $record->photo_path : null,
                'roll_number' => is_numeric($record->roll_number) ? (int) $record->roll_number : null,
                'section_id' => (string) $record->section_id,
                'section_label' => $record->class_name.' – '.$record->section_name,
                'status' => $status,
                'remark' => is_string($record->remark) && $record->remark !== '' ? $record->remark : null,
                'absent_streak' => $absentStreaks[$enrollmentId] ?? 0,
                'guardian_name' => $withGuardians && is_string($record->guardian_name ?? null) ? $record->guardian_name : null,
                'guardian_mobile' => $withGuardians && is_string($record->guardian_mobile ?? null) ? $record->guardian_mobile : null,
            ];
        }

        return array_values($rows);
    }

    /**
     * Build the query for enrollments that were on a register on the given date.
     */
    public function activeEnrollmentQuery(School $school, string $date): Builder
    {
        return DB::table('enrollments')
            ->where('school_id', $school->id)
            ->where('enrolled_on', '<=', $date)
            ->where(static function (Builder $query) use ($date): void {
                $query->whereNull('left_on')
                    ->orWhere('left_on', '>', $date);
            });
    }

    /**
     * Count, for each enrollment, how many of its latest marked days in a row up to the date were absences.
     *
     * @param  list<string>  $enrollmentIds
     * @return array<string, int>
     */
    private function absentStreaks(School $school, string $date, array $enrollmentIds): array
    {
        $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        if ($enrollmentIds === [] || ! $parsedDate instanceof CarbonImmutable) {
            return [];
        }

        $history = DB::table('attendance_records')
            ->where('school_id', $school->id)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where('date', '<=', $date)
            ->where('date', '>', $parsedDate->subDays(self::STREAK_LOOKBACK_DAYS)->toDateString())
            ->orderBy('enrollment_id')
            ->orderByDesc('date')
            ->get(['enrollment_id', 'status']);

        $streaks = [];
        $closed = [];

        foreach ($history as $record) {
            $enrollmentId = (string) $record->enrollment_id;

            if (isset($closed[$enrollmentId])) {
                continue;
            }

            if ($record->status !== AttendanceStatus::Absent->value) {
                $closed[$enrollmentId] = true;

                continue;
            }

            $streaks[$enrollmentId] = ($streaks[$enrollmentId] ?? 0) + 1;
        }

        return $streaks;
    }
}
