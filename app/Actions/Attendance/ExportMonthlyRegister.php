<?php

namespace App\Actions\Attendance;

use App\Actions\Students\Import\StudentImportColumns;
use App\Enums\AttendanceStatus;
use App\Models\AttendanceSession;
use App\Models\Holiday;
use App\Models\Section;
use App\Models\User;
use App\Support\IndianDate;
use App\Support\SpreadsheetCell;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ExportMonthlyRegister
{
    /**
     * Maximum monthly register exports allowed per staff member per school within one hour.
     */
    public const int HOURLY_LIMIT = 30;

    /**
     * Build the per-school, per-user rate limiter key for monthly register exports.
     */
    public static function rateLimitKey(string $schoolId, string $userId): string
    {
        return "attendance-register-export:{$schoolId}:{$userId}";
    }

    /**
     * Build a temporary XLSX monthly register in storage/app/private/tmp using at most three data queries.
     */
    public function buildTempFile(User $actor, Section $section, string $month): string
    {
        $school = CurrentSchool::getOrFail();

        if ($section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $actor->unsetRelation('roles')->unsetRelation('permissions');
        Gate::forUser($actor)->authorize('export', [AttendanceSession::class, $section]);

        $normalizedMonth = trim($month);

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $normalizedMonth) !== 1) {
            throw ValidationException::withMessages([
                'month' => __('Choose a valid month (YYYY-MM).'),
            ]);
        }

        $currentMonthStr = $school->today()->format('Y-m');

        if ($normalizedMonth > $currentMonthStr) {
            throw ValidationException::withMessages([
                'month' => __('Attendance registers cannot be exported for future months.'),
            ]);
        }

        $rateLimitKey = self::rateLimitKey($school->id, $actor->id);

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::HOURLY_LIMIT)) {
            $retryMinutes = max(1, (int) ceil(RateLimiter::availableIn($rateLimitKey) / 60));

            throw ValidationException::withMessages([
                'export' => __('Too many attendance register exports. Try again in :minutes minute(s).', [
                    'minutes' => $retryMinutes,
                ]),
            ]);
        }

        RateLimiter::hit($rateLimitKey, 3600);

        $monthStart = CarbonImmutable::createFromFormat('!Y-m', $normalizedMonth, IndianDate::TIMEZONE);

        if (! $monthStart instanceof CarbonImmutable) {
            throw ValidationException::withMessages([
                'month' => __('Choose a valid month (YYYY-MM).'),
            ]);
        }

        $monthStart = $monthStart->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();
        $monthStartStr = $monthStart->toDateString();
        $monthEndStr = $monthEnd->toDateString();
        $monthStartNextStr = $monthStart->addDay()->toDateString();
        $monthEndNextStr = $monthEnd->addDay()->toDateString();
        $daysInMonth = $monthStart->daysInMonth;

        // Query 1: Students active in this section at any point in the month (or marked in it).
        $students = DB::table('enrollments')
            ->join('students', static function (JoinClause $join) use ($school): void {
                $join->on('students.id', '=', 'enrollments.student_id')
                    ->where('students.school_id', '=', $school->id);
            })
            ->where('enrollments.school_id', '=', $school->id)
            ->where(static function (Builder $query) use ($section, $school, $monthStartStr, $monthEndStr, $monthStartNextStr, $monthEndNextStr): void {
                $query->where(static function (Builder $activeQuery) use ($section, $monthStartNextStr, $monthEndNextStr): void {
                    $activeQuery->where('enrollments.section_id', '=', $section->id)
                        ->where('enrollments.enrolled_on', '<', $monthEndNextStr)
                        ->where(static function (Builder $exitQuery) use ($monthStartNextStr): void {
                            $exitQuery->whereNull('enrollments.left_on')
                                ->orWhere('enrollments.left_on', '>=', $monthStartNextStr);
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
            ]);

        // Query 2: All daily attendance records saved for this section across the month.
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

        /** @var array<string, array<string, string>> $recordsMap */
        $recordsMap = [];

        foreach ($rawRecords as $record) {
            $enrollmentId = (string) $record->enrollment_id;
            $dateStr = $this->extractDateString($record->record_date);
            $recordsMap[$enrollmentId][$dateStr] = (string) $record->status;
        }

        // Query 3: Declared holidays in this school overlapping the month.
        $monthEndDay = $monthEnd->startOfDay();
        $holidays = Holiday::query()
            ->where('school_id', $school->id)
            ->overlappingRange($monthStartStr, $monthEndStr)
            ->get(['starts_on', 'ends_on']);

        $holidayLookup = [];

        foreach ($holidays as $holiday) {
            $cursor = $holiday->starts_on->greaterThan($monthStart) ? $holiday->starts_on : $monthStart;
            $rangeEnd = $holiday->ends_on->lessThan($monthEndDay) ? $holiday->ends_on : $monthEndDay;

            while ($cursor->lessThanOrEqualTo($rangeEnd)) {
                $holidayLookup[$cursor->toDateString()] = true;
                $cursor = $cursor->addDay();
            }
        }

        /** @var list<array{day: int, date_str: string, weekday_initial: string, is_non_working: bool}> $calendarDays */
        $calendarDays = [];

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dayDate = $monthStart->day($day);
            $dateStr = $dayDate->toDateString();
            $calendarDays[] = [
                'day' => $day,
                'date_str' => $dateStr,
                'weekday_initial' => substr($dayDate->format('D'), 0, 1),
                'is_non_working' => $school->isWeeklyOff($dayDate) || isset($holidayLookup[$dateStr]),
            ];
        }

        $sectionLabel = $section->relationLoaded('schoolClass')
            ? $section->schoolClass->name.' - '.$section->name
            : $section->name;

        $tempPath = StudentImportColumns::allocateTempXlsxPath('attendance-register');
        $writer = null;

        try {
            $writer = StudentImportColumns::openXlsxWriter($tempPath, 'Monthly register');

            // Dynamic header banner, student names, and labels go through SpreadsheetCell::escapeFormula; static tokens ('-', status codes) stay literal.
            $writer->addRow(Row::fromValues([
                SpreadsheetCell::escapeFormula("{$school->name} — {$sectionLabel} — {$monthStart->format('F Y')}"),
            ]));

            $headers = [
                SpreadsheetCell::escapeFormula('Roll No'),
                SpreadsheetCell::escapeFormula('Student Name'),
            ];

            foreach ($calendarDays as $calendarDay) {
                $headers[] = (string) $calendarDay['day'];
            }

            foreach (['P', 'A', 'L', 'H', 'LV', 'Days Marked', 'Attendance %'] as $summaryHeader) {
                $headers[] = SpreadsheetCell::escapeFormula($summaryHeader);
            }

            $writer->addRow(Row::fromValues($headers));

            $weekdayRow = [
                '',
                SpreadsheetCell::escapeFormula('Day'),
            ];

            foreach ($calendarDays as $calendarDay) {
                $weekdayRow[] = $calendarDay['weekday_initial'];
            }

            foreach (['P', 'A', 'L', 'H', 'LV', 'Days Marked', 'Attendance %'] as $unusedHeader) {
                $weekdayRow[] = '';
            }

            $writer->addRow(Row::fromValues($weekdayRow));

            /** @var array<int, int> $dayPresentCounts */
            $dayPresentCounts = array_fill(1, $daysInMonth, 0);

            /** @var array<int, bool> $dayHasRecords */
            $dayHasRecords = array_fill(1, $daysInMonth, false);

            $sectionTotals = [
                AttendanceStatus::Present->value => 0,
                AttendanceStatus::Absent->value => 0,
                AttendanceStatus::Late->value => 0,
                AttendanceStatus::HalfDay->value => 0,
                AttendanceStatus::Leave->value => 0,
            ];

            foreach ($students as $student) {
                $enrollmentId = (string) $student->enrollment_id;
                $enrolledOnStr = $this->extractDateString($student->enrolled_on);
                $leftOnStr = $student->left_on !== null
                    ? $this->extractDateString($student->left_on)
                    : null;
                $isCurrentlyInSection = (string) $student->current_section_id === $section->id;

                $rollCell = $student->roll_number !== null && is_numeric($student->roll_number)
                    ? (int) $student->roll_number
                    : SpreadsheetCell::escapeFormula('—');

                $rowCells = [
                    $rollCell,
                    SpreadsheetCell::escapeFormula((string) $student->student_name),
                ];

                $studentCounts = [
                    AttendanceStatus::Present->value => 0,
                    AttendanceStatus::Absent->value => 0,
                    AttendanceStatus::Late->value => 0,
                    AttendanceStatus::HalfDay->value => 0,
                    AttendanceStatus::Leave->value => 0,
                ];

                foreach ($calendarDays as $calendarDay) {
                    $day = $calendarDay['day'];
                    $dateStr = $calendarDay['date_str'];
                    $rawStatus = $recordsMap[$enrollmentId][$dateStr] ?? null;

                    if ($rawStatus !== null) {
                        $status = AttendanceStatus::from($rawStatus);
                        $studentCounts[$status->value]++;
                        $sectionTotals[$status->value]++;
                        $dayHasRecords[$day] = true;

                        if ($status->countsAsPresent()) {
                            $dayPresentCounts[$day]++;
                        }

                        $rowCells[] = $status->shortLabel();

                        continue;
                    }

                    $activeOnDay = $isCurrentlyInSection
                        && $dateStr >= $enrolledOnStr
                        && ($leftOnStr === null || $dateStr < $leftOnStr);

                    if (! $activeOnDay) {
                        $rowCells[] = '';

                        continue;
                    }

                    $rowCells[] = $calendarDay['is_non_working'] ? '-' : '';
                }

                $daysMarked = array_sum($studentCounts);
                $percentage = AttendanceStatus::weightedPercentage(
                    $studentCounts[AttendanceStatus::Present->value],
                    $studentCounts[AttendanceStatus::Absent->value],
                    $studentCounts[AttendanceStatus::Late->value],
                    $studentCounts[AttendanceStatus::HalfDay->value],
                    $studentCounts[AttendanceStatus::Leave->value],
                );

                $rowCells[] = $studentCounts[AttendanceStatus::Present->value];
                $rowCells[] = $studentCounts[AttendanceStatus::Absent->value];
                $rowCells[] = $studentCounts[AttendanceStatus::Late->value];
                $rowCells[] = $studentCounts[AttendanceStatus::HalfDay->value];
                $rowCells[] = $studentCounts[AttendanceStatus::Leave->value];
                $rowCells[] = $daysMarked;
                $rowCells[] = $percentage ?? '';

                $writer->addRow(Row::fromValues($rowCells));
            }

            $footerCells = [
                '',
                SpreadsheetCell::escapeFormula('Daily present count'),
            ];

            foreach ($calendarDays as $calendarDay) {
                $day = $calendarDay['day'];

                if ($dayHasRecords[$day]) {
                    $footerCells[] = $dayPresentCounts[$day];
                } elseif ($calendarDay['is_non_working']) {
                    $footerCells[] = '-';
                } else {
                    $footerCells[] = '';
                }
            }

            $totalDaysMarked = array_sum($sectionTotals);
            $sectionPercentage = AttendanceStatus::weightedPercentage(
                $sectionTotals[AttendanceStatus::Present->value],
                $sectionTotals[AttendanceStatus::Absent->value],
                $sectionTotals[AttendanceStatus::Late->value],
                $sectionTotals[AttendanceStatus::HalfDay->value],
                $sectionTotals[AttendanceStatus::Leave->value],
            );

            $footerCells[] = $sectionTotals[AttendanceStatus::Present->value];
            $footerCells[] = $sectionTotals[AttendanceStatus::Absent->value];
            $footerCells[] = $sectionTotals[AttendanceStatus::Late->value];
            $footerCells[] = $sectionTotals[AttendanceStatus::HalfDay->value];
            $footerCells[] = $sectionTotals[AttendanceStatus::Leave->value];
            $footerCells[] = $totalDaysMarked;
            $footerCells[] = $sectionPercentage ?? '';

            $writer->addRow(Row::fromValues($footerCells));

            $writer->close();
            $writer = null;

            return $tempPath;
        } catch (Throwable $exception) {
            if ($writer instanceof Writer) {
                try {
                    $writer->close();
                } catch (Throwable) {
                }
            }

            @unlink($tempPath);

            throw $exception;
        }
    }

    /**
     * Stream the generated monthly attendance register XLSX file and delete the temp file immediately after streaming.
     */
    public function toDownloadResponse(User $actor, Section $section, string $month): StreamedResponse
    {
        $school = CurrentSchool::getOrFail();
        $tempPath = $this->buildTempFile($actor, $section, $month);

        $schoolSlug = Str::slug($school->name) ?: 'school';
        $sectionLabel = $section->relationLoaded('schoolClass')
            ? $section->schoolClass->name.'-'.$section->name
            : $section->name;
        $sectionSlug = Str::slug($sectionLabel) ?: 'section';
        $filename = "{$schoolSlug}-attendance-{$sectionSlug}-{$month}.xlsx";

        return response()->streamDownload(static function () use ($tempPath): void {
            try {
                readfile($tempPath);
            } finally {
                @unlink($tempPath);
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Extract a canonical Y-m-d string from a Carbon date or raw SQL DATE column without extra parsing.
     */
    private function extractDateString(mixed $value): string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        return is_string($value) ? substr($value, 0, 10) : '';
    }
}
