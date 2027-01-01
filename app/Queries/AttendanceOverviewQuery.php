<?php

namespace App\Queries;

use App\Enums\AttendanceStatus;
use App\Models\AcademicYear;
use App\Models\AttendanceSession;
use App\Models\Membership;
use App\Models\School;
use App\Models\Section;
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
 */
final readonly class AttendanceOverviewQuery
{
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
     * Map each given user ID to the membership ID of their staff profile in the school, for profile links.
     *
     * Users without a staff profile in the school are left out. Uses one query, or none for an empty list.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function staffProfileMembershipIds(string $schoolId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var array<string, string> */
        return Membership::query()
            ->join('staff_profiles', static function (JoinClause $join) use ($schoolId): void {
                $join->on('staff_profiles.membership_id', '=', 'memberships.id')
                    ->where('staff_profiles.school_id', '=', $schoolId);
            })
            ->where('memberships.school_id', $schoolId)
            ->whereIn('memberships.user_id', $userIds)
            ->pluck('memberships.id', 'memberships.user_id')
            ->all();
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
}
