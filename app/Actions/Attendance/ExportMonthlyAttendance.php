<?php

namespace App\Actions\Attendance;

use App\Enums\AttendanceStatus;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\AttendanceSession;
use App\Models\Section;
use App\Models\User;
use App\Queries\MonthlyAttendanceQuery;
use App\Support\Spreadsheet;
use App\Support\SpreadsheetCell;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ExportMonthlyAttendance
{
    public function __construct(
        private MonthlyAttendanceQuery $monthlyRegister,
    ) {}

    /**
     * Maximum monthly attendance exports allowed per staff member per school within one hour.
     */
    public const int HOURLY_LIMIT = 30;

    /**
     * Build the per-school, per-user rate limiter key for monthly attendance exports.
     */
    public static function rateLimitKey(string $schoolId, string $userId): string
    {
        return "monthly-attendance-export:{$schoolId}:{$userId}";
    }

    /**
     * Build a temporary XLSX of monthly attendance in storage/app/private/tmp using at most three data queries (see MonthlyAttendanceQuery).
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Section>
     * @throws ValidationException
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
                'month' => __('Monthly attendance cannot be exported for future months.'),
            ]);
        }

        $rateLimitKey = self::rateLimitKey($school->id, $actor->id);

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::HOURLY_LIMIT)) {
            $retryMinutes = max(1, (int) ceil(RateLimiter::availableIn($rateLimitKey) / 60));

            throw ValidationException::withMessages([
                'export' => __('Too many monthly attendance exports. Try again in :minutes minute(s).', [
                    'minutes' => $retryMinutes,
                ]),
            ]);
        }

        RateLimiter::hit($rateLimitKey, 3600);

        $monthStart = CarbonImmutable::createFromFormat('!Y-m', $normalizedMonth);

        if (! $monthStart instanceof CarbonImmutable) {
            throw ValidationException::withMessages([
                'month' => __('Choose a valid month (YYYY-MM).'),
            ]);
        }

        $register = $this->monthlyRegister->build($school, $section, $monthStart);

        $sectionLabel = $section->relationLoaded('schoolClass')
            ? $section->schoolClass->name.' - '.$section->name
            : $section->name;

        $tempPath = Spreadsheet::allocateTempXlsxPath('monthly-attendance');
        $writer = null;

        try {
            $writer = Spreadsheet::openXlsxWriter($tempPath, 'Monthly attendance');

            // Dynamic header banner, student names, and labels go through SpreadsheetCell::escapeFormula; static tokens ('-', status codes) stay literal.
            $writer->addRow(Row::fromValues([
                SpreadsheetCell::escapeFormula("{$school->name} — {$sectionLabel} — {$monthStart->format('F Y')}"),
            ]));

            $summaryHeaders = ['P', 'A', 'L', 'H', 'LV', 'Days Marked', 'Attendance %'];
            $headers = [
                SpreadsheetCell::escapeFormula('Roll No'),
                SpreadsheetCell::escapeFormula('Student Name'),
            ];
            $weekdayRow = [
                '',
                SpreadsheetCell::escapeFormula('Day'),
            ];

            foreach ($register['days'] as $calendarDay) {
                $headers[] = (string) $calendarDay['day'];
                $weekdayRow[] = $calendarDay['weekday_initial'];
            }

            foreach ($summaryHeaders as $summaryHeader) {
                $headers[] = SpreadsheetCell::escapeFormula($summaryHeader);
                $weekdayRow[] = '';
            }

            $writer->addRow(Row::fromValues($headers));
            $writer->addRow(Row::fromValues($weekdayRow));

            foreach ($register['rows'] as $row) {
                $rowCells = [
                    $row['roll_number'] ?? SpreadsheetCell::escapeFormula('—'),
                    SpreadsheetCell::escapeFormula($row['student_name']),
                ];

                foreach ($register['days'] as $calendarDay) {
                    $cell = $row['cells'][$calendarDay['day']] ?? null;
                    $status = is_string($cell) ? AttendanceStatus::tryFrom($cell) : null;
                    $rowCells[] = $status instanceof AttendanceStatus ? $status->shortLabel() : ($cell ?? '');
                }

                foreach (AttendanceStatus::cases() as $status) {
                    $rowCells[] = $row['counts'][$status->value] ?? 0;
                }

                $rowCells[] = $row['days_marked'];
                $rowCells[] = $row['percentage'] ?? '';

                $writer->addRow(Row::fromValues($rowCells));
            }

            $footerCells = [
                '',
                SpreadsheetCell::escapeFormula('Daily present count'),
            ];

            foreach ($register['days'] as $calendarDay) {
                $presentCount = $register['daily_present'][$calendarDay['day']] ?? null;
                $footerCells[] = $presentCount ?? ($calendarDay['is_non_working'] ? '-' : '');
            }

            foreach (AttendanceStatus::cases() as $status) {
                $footerCells[] = $register['totals'][$status->value] ?? 0;
            }

            $footerCells[] = $register['days_marked'];
            $footerCells[] = $register['percentage'] ?? '';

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
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Section>
     * @throws ValidationException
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
        $filename = "{$schoolSlug}-monthly-attendance-{$sectionSlug}-{$month}.xlsx";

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
}
