<?php

namespace App\Queries;

use App\Enums\AttendanceStatus;
use App\Models\School;
use App\Models\Section;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * A section's month of attendance as a students-by-days grid, for the in-app register and its XLSX export.
 *
 * Each cell holds a status value, '-' for a non-working day, '' for a working day nobody marked,
 * or null for a day the student was not on the section's register.
 *
 * @phpstan-type RegisterDay array{day: int, date: string, weekday_initial: string, is_non_working: bool}
 * @phpstan-type RegisterRow array{enrollment_id: string, roll_number: int|null, student_name: string, photo_path: string|null, cells: array<int, string|null>, counts: array<string, int>, days_marked: int, percentage: float|null}
 * @phpstan-type MonthlyRegister array{days: list<RegisterDay>, rows: list<RegisterRow>, daily_present: array<int, int|null>, totals: array<string, int>, days_marked: int, percentage: float|null}
 */
final readonly class MonthlyAttendanceQuery
{
    public function __construct(
        private SchoolCalendarQuery $calendar,
    ) {}

    /**
     * Build the register for one section and month using a constant number of data queries.
     *
     * @return MonthlyRegister
     */
    public function build(School $school, Section $section, CarbonImmutable $monthStart): array
    {
        $monthStart = $monthStart->startOfMonth();
        $monthEnd = $monthStart->endOfMonth()->startOfDay();
        $monthStartStr = $monthStart->toDateString();
        $monthEndStr = $monthEnd->toDateString();
        $daysInMonth = $monthStart->daysInMonth;

        // Query 1: students on this section's register at any point in the month, or marked in it.
        $students = DB::table('enrollments')
            ->join('students', static function (JoinClause $join) use ($school): void {
                $join->on('students.id', '=', 'enrollments.student_id')
                    ->where('students.school_id', '=', $school->id);
            })
            ->where('enrollments.school_id', '=', $school->id)
            ->where(static function (Builder $query) use ($section, $school, $monthStartStr, $monthEndStr): void {
                $query->where(static function (Builder $activeQuery) use ($section, $monthStartStr, $monthEndStr): void {
                    $activeQuery->where('enrollments.section_id', '=', $section->id)
                        ->where('enrollments.enrolled_on', '<=', $monthEndStr)
                        ->where(static function (Builder $exitQuery) use ($monthStartStr): void {
                            $exitQuery->whereNull('enrollments.left_on')
                                ->orWhere('enrollments.left_on', '>', $monthStartStr);
                        });
                })->orWhereExists(static function (Builder $recordQuery) use ($section, $school, $monthStartStr, $monthEndStr): void {
                    $recordQuery->select(DB::raw('1'))
                        ->from('attendance_records as ar')
                        ->join('attendance_sessions as ats', static function (JoinClause $join) use ($school): void {
                            $join->on('ats.id', '=', 'ar.attendance_session_id')
                                ->where('ats.school_id', '=', $school->id);
                        })
                        ->whereColumn('ar.enrollment_id', 'enrollments.id')
                        ->where('ar.school_id', '=', $school->id)
                        ->where('ats.section_id', '=', $section->id)
                        ->where('ats.date', '>=', $monthStartStr)
                        ->where('ats.date', '<=', $monthEndStr);
                });
            })
            ->orderByRaw('CASE WHEN enrollments.roll_number IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('enrollments.roll_number')
            ->orderBy('students.name')
            ->get([
                'enrollments.id as enrollment_id',
                'enrollments.section_id as current_section_id',
                'enrollments.roll_number as roll_number',
                'enrollments.enrolled_on as enrolled_on',
                'enrollments.left_on as left_on',
                'students.name as student_name',
                'students.photo_path as photo_path',
            ]);

        // Query 2: every record saved on this section's registers in the month.
        $rawRecords = DB::table('attendance_records as ar')
            ->join('attendance_sessions as ats', static function (JoinClause $join) use ($school): void {
                $join->on('ats.id', '=', 'ar.attendance_session_id')
                    ->where('ats.school_id', '=', $school->id);
            })
            ->where('ar.school_id', '=', $school->id)
            ->where('ats.section_id', '=', $section->id)
            ->where('ats.date', '>=', $monthStartStr)
            ->where('ats.date', '<=', $monthEndStr)
            ->get([
                'ar.enrollment_id as enrollment_id',
                'ar.date as record_date',
                'ar.status as status',
            ]);

        /** @var array<string, array<string, AttendanceStatus>> $recordsMap */
        $recordsMap = [];

        foreach ($rawRecords as $record) {
            $status = AttendanceStatus::tryFrom((string) $record->status);

            if ($status instanceof AttendanceStatus) {
                $recordsMap[(string) $record->enrollment_id][self::dateString($record->record_date)] = $status;
            }
        }

        // Query 3: holidays overlapping the month.
        $calendar = $this->calendar->forRange($school, $monthStartStr, $monthEndStr);

        $days = [];

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dayDate = $monthStart->day($day);
            $dateStr = $dayDate->toDateString();

            $days[] = [
                'day' => $day,
                'date' => $dateStr,
                'weekday_initial' => substr($dayDate->format('D'), 0, 1),
                'is_non_working' => ! $calendar->isWorkingDay($dateStr),
            ];
        }

        /** @var array<int, int|null> $dailyPresent */
        $dailyPresent = array_fill(1, $daysInMonth, null);
        $totals = self::emptyCounts();
        $rows = [];

        foreach ($students as $student) {
            $enrollmentId = (string) $student->enrollment_id;
            $enrolledOn = self::dateString($student->enrolled_on);
            $leftOn = $student->left_on !== null ? self::dateString($student->left_on) : null;
            $isCurrentlyInSection = (string) $student->current_section_id === $section->id;
            $counts = self::emptyCounts();
            $cells = [];

            foreach ($days as $calendarDay) {
                $day = $calendarDay['day'];
                $status = $recordsMap[$enrollmentId][$calendarDay['date']] ?? null;

                if ($status instanceof AttendanceStatus) {
                    $counts[$status->value]++;
                    $totals[$status->value]++;
                    $dailyPresent[$day] = ($dailyPresent[$day] ?? 0) + ($status->countsAsPresent() ? 1 : 0);
                    $cells[$day] = $status->value;

                    continue;
                }

                $onRegister = $isCurrentlyInSection
                    && $calendarDay['date'] >= $enrolledOn
                    && ($leftOn === null || $calendarDay['date'] < $leftOn);

                $cells[$day] = match (true) {
                    ! $onRegister => null,
                    $calendarDay['is_non_working'] => '-',
                    default => '',
                };
            }

            $rows[] = [
                'enrollment_id' => $enrollmentId,
                'roll_number' => is_numeric($student->roll_number) ? (int) $student->roll_number : null,
                'student_name' => (string) $student->student_name,
                'photo_path' => is_string($student->photo_path) ? $student->photo_path : null,
                'cells' => $cells,
                'counts' => $counts,
                'days_marked' => array_sum($counts),
                'percentage' => self::percentageOf($counts),
            ];
        }

        return [
            'days' => $days,
            'rows' => $rows,
            'daily_present' => $dailyPresent,
            'totals' => $totals,
            'days_marked' => array_sum($totals),
            'percentage' => self::percentageOf($totals),
        ];
    }

    /**
     * Get a zero count for every status, keyed by status value.
     *
     * @return array<string, int>
     */
    private static function emptyCounts(): array
    {
        $counts = [];

        foreach (AttendanceStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        return $counts;
    }

    /**
     * Get the weighted attendance percentage of a status count map.
     *
     * @param  array<string, int>  $counts
     */
    private static function percentageOf(array $counts): ?float
    {
        return AttendanceStatus::weightedPercentage(
            $counts[AttendanceStatus::Present->value] ?? 0,
            $counts[AttendanceStatus::Absent->value] ?? 0,
            $counts[AttendanceStatus::Late->value] ?? 0,
            $counts[AttendanceStatus::HalfDay->value] ?? 0,
            $counts[AttendanceStatus::Leave->value] ?? 0,
        );
    }

    /**
     * Read a Y-m-d string from a Carbon date or a raw SQL DATE column.
     */
    private static function dateString(mixed $value): string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        return is_string($value) ? substr($value, 0, 10) : '';
    }
}
