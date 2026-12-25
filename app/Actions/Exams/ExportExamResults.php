<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Data\SectionResults;
use App\Actions\Students\Import\StudentImportColumns;
use App\Concerns\InteractsWithTenantActions;
use App\Enums\ExamMarkStatus;
use App\Enums\ExamResultStatus;
use App\Models\Exam;
use App\Models\School;
use App\Models\Section;
use App\Models\User;
use App\Support\ExamMarkCell;
use App\Support\IndianDate;
use App\Support\SpreadsheetCell;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Download one section's exam results as an XLSX file: each paper's parts, total, and grade, then each student's
 * total, percentage, grade, and result, with the pass, fail, and incomplete counts below.
 */
class ExportExamResults
{
    use InteractsWithTenantActions;

    /**
     * Maximum results downloads allowed per staff member per school within one hour.
     */
    public const int HOURLY_LIMIT = 30;

    public function __construct(
        private ResolveSectionResults $resolveSectionResults,
    ) {}

    /**
     * Build the per-school, per-user rate limiter key for results downloads.
     */
    public static function rateLimitKey(string $schoolId, string $userId): string
    {
        return "exam-results-export:{$schoolId}:{$userId}";
    }

    /**
     * Build a temporary XLSX results file in storage/app/private/tmp and return its path.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function buildTempFile(User $actor, Exam $exam, Section $section): string
    {
        $school = CurrentSchool::getOrFail();

        // Enforce Exams access (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'viewAny', Exam::class);

        if ($exam->school_id !== $school->id || $section->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$section->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'viewResults', [$exam, $section]);

        $rateLimitKey = self::rateLimitKey($school->id, $actor->id);

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::HOURLY_LIMIT)) {
            $retryMinutes = max(1, (int) ceil(RateLimiter::availableIn($rateLimitKey) / 60));

            throw ValidationException::withMessages([
                'export' => __('Too many results downloads. Try again in :minutes minute(s).', ['minutes' => $retryMinutes]),
            ]);
        }

        RateLimiter::hit($rateLimitKey, 3600);

        $results = $this->resolveSectionResults->handle($exam, $section);

        $tempPath = StudentImportColumns::allocateTempXlsxPath('exam-results');
        $writer = null;

        try {
            $writer = StudentImportColumns::openXlsxWriter($tempPath, 'Results');
            $this->writeSheet($writer, $school, $exam, $section, $results);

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
     * Stream the generated results file and delete it right after streaming.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function toDownloadResponse(User $actor, Exam $exam, Section $section): StreamedResponse
    {
        $school = CurrentSchool::getOrFail();
        $tempPath = $this->buildTempFile($actor, $exam, $section);

        $schoolSlug = Str::slug($school->name) ?: 'school';
        $examSlug = Str::slug($exam->name) ?: 'exam';
        $sectionSlug = Str::slug($this->sectionLabel($section, '-')) ?: 'section';

        return response()->streamDownload(static function () use ($tempPath): void {
            try {
                readfile($tempPath);
            } finally {
                @unlink($tempPath);
            }
        }, "{$schoolSlug}-{$examSlug}-results-{$sectionSlug}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Write the title rows, one row per student, and the counts and legend below.
     *
     * Names typed by staff go through SpreadsheetCell::escapeFormula; marks and percentages are written as numbers.
     */
    private function writeSheet(Writer $writer, School $school, Exam $exam, Section $section, SectionResults $results): void
    {
        $exam->loadMissing('academicYear:id,school_id,name,closed_at');

        $writer->addRow(Row::fromValues([
            SpreadsheetCell::escapeFormula("{$school->name} — {$exam->name} — {$this->sectionLabel($section, ' – ')}"),
        ]));

        $finality = match (true) {
            $exam->locked_at !== null => __('Final: locked on :date', ['date' => IndianDate::formatDateTime($exam->locked_at)]),
            $exam->academicYear->isClosed() => __('Final: the academic year is closed'),
            default => __('Provisional: marks can still change until the exam is locked'),
        };

        $writer->addRow(Row::fromValues([
            SpreadsheetCell::escapeFormula(__(':year · Grades: :scale · :finality', [
                'year' => $exam->academicYear->name,
                'scale' => $results->examClass->gradeScale->name,
                'finality' => $finality,
            ])),
        ]));

        $writer->addRow(Row::fromValues(SpreadsheetCell::escapeRow($this->headers($results))));

        foreach ($results->students as $student) {
            $cells = [
                $student->rollNumber ?? '—',
                SpreadsheetCell::escapeFormula($student->hasLeft ? __(':name (Left)', ['name' => $student->studentName]) : $student->studentName),
            ];

            foreach ($results->papers as $paper) {
                $paperResult = $student->papers[$paper->id];

                if ($paper->components->count() > 1) {
                    foreach ($paper->components as $component) {
                        $cells[] = $this->cellValue($paperResult->cells[$component->id] ?? ExamMarkCell::BLANK);
                    }
                }

                $cells[] = $this->cellValue($paperResult->display());
                $cells[] = SpreadsheetCell::escapeFormula($paperResult->grade ?? '');
            }

            $cells[] = $student->totalObtained !== null ? (float) $student->totalObtained : '';
            $cells[] = $student->totalMaxMarks ?? '';
            $cells[] = $student->percent !== null ? (float) $student->percent : '';
            $cells[] = SpreadsheetCell::escapeFormula($student->grade ?? '');
            $cells[] = $student->status?->label() ?? '';

            $writer->addRow(Row::fromValues($cells));
        }

        $writer->addRow(Row::fromValues([]));

        foreach ([ExamResultStatus::Pass, ExamResultStatus::Fail, ExamResultStatus::Incomplete] as $status) {
            $writer->addRow(Row::fromValues(['', $status->label(), $results->countWithStatus($status)]));
        }

        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues([
            '',
            __('AB = absent (counts as 0). EX = exempt (left out of the total). A blank box means the marks are not entered yet.'),
        ]));
    }

    /**
     * Get the header row: a column per paper part when a paper has parts, then each paper's total and grade.
     *
     * @return list<string>
     */
    private function headers(SectionResults $results): array
    {
        $headers = [__('Roll No'), __('Student Name')];

        foreach ($results->papers as $paper) {
            $subject = $paper->subject->name;

            if ($paper->components->count() > 1) {
                foreach ($paper->components as $component) {
                    $headers[] = "{$subject} {$component->name} ({$component->max_marks})";
                }

                $headers[] = __(':subject Total (:max)', ['subject' => $subject, 'max' => $paper->maxMarks()]);
            } else {
                $headers[] = "{$subject} ({$paper->maxMarks()})";
            }

            $headers[] = __(':subject Grade', ['subject' => $subject]);
        }

        return [...$headers, __('Total'), __('Out Of'), __('Percentage'), __('Grade'), __('Result')];
    }

    /**
     * Write marks as a number and AB, EX, or a blank box as text.
     */
    private function cellValue(string $cell): float|string
    {
        return ExamMarkCell::status($cell) === ExamMarkStatus::Present ? (float) $cell : $cell;
    }

    /**
     * Get the section's name with its class, such as "Class 5 – A".
     */
    private function sectionLabel(Section $section, string $separator): string
    {
        $section->loadMissing('schoolClass:id,school_id,name');

        return $section->schoolClass->name.$separator.$section->name;
    }
}
