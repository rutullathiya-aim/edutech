<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Actions\Exams\Data\MarksSheet;
use App\Actions\Exams\Data\MarksSheetRow;
use App\Enums\ExamMarkStatus;
use App\Models\Exam;
use App\Models\ExamPaper;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Support\ExamMarkCell;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Save the marks typed into one section's grid for one paper, merging with marks others saved meanwhile.
 *
 * Every cell arrives with the value the grid loaded. Cells left as loaded are never written, so two people can fill
 * different parts of one grid at the same time. A cell someone else changed since the grid loaded is a conflict:
 * nothing is saved, and each conflicting cell is reported with the value saved now.
 *
 * Lock order: academic_year (shared) -> section (shared) -> exam (shared) -> exam_paper -> membership. Holding the
 * paper for update serializes saves of its marks, so each save compares against what is really saved.
 *
 * @phpstan-type CellChange array{enrollment_id: string, component_id: string, mark_id: string|null, from: string, to: string}
 */
class SaveExamMarks
{
    use InteractsWithExamActions;

    /**
     * Message shown when marks are saved in a closed academic year.
     */
    public const string CLOSED_YEAR_MARKS_MESSAGE = 'This academic year is closed, so its marks cannot change.';

    /**
     * Message shown when marks of a locked exam are saved.
     */
    public const string LOCKED_EXAM_MARKS_MESSAGE = 'This exam is locked, so its marks cannot change.';

    /**
     * Rows written per upsert or delete statement.
     */
    private const int WRITE_CHUNK_SIZE = 200;

    public function __construct(
        private ResolveMarksSheet $resolveMarksSheet,
    ) {}

    /**
     * Save the changed cells in one transaction and log them once, returning how many cells changed.
     *
     * @param  array<array-key, mixed>  $entries  Typed cells: enrollment ULID => paper part ULID => input
     * @param  array<array-key, mixed>  $loadedCells  Canonical cells the grid loaded, in the same shape; a missing cell was blank
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, Section $section, ExamPaper $paper, array $entries, array $loadedCells): int
    {
        $school = CurrentSchool::getOrFail();

        // Enforce the marks permission (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'enterAnyMarks', Exam::class);

        if ($exam->school_id !== $school->id || $section->school_id !== $school->id || $paper->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(ExamPaper::class, [$paper->id]);
        }

        return $this->transactionWithBackoff(function () use ($actor, $school, $exam, $section, $paper, $entries, $loadedCells): int {
            $lockedYear = $this->lockExamYear($school->id, $exam->academic_year_id);

            $lockedSection = Section::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($section->id)
                ->sharedLock()
                ->firstOrFail();

            $lockedExam = Exam::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('academic_year_id', $lockedYear->id)
                ->whereKey($exam->id)
                ->sharedLock()
                ->firstOrFail();

            $lockedPaper = ExamPaper::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->where('exam_id', $lockedExam->id)
                ->whereKey($paper->id)
                ->lockForUpdate()
                ->with([
                    'components' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class),
                    'examClass' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class),
                ])
                ->firstOrFail();

            if ($lockedPaper->examClass->class_id !== $lockedSection->class_id) {
                throw (new ModelNotFoundException)->setModel(ExamPaper::class, [$paper->id]);
            }

            $lockedExam->setRelation('academicYear', $lockedYear);

            if ($lockedYear->isClosed()) {
                throw ValidationException::withMessages([
                    'marks' => __(self::CLOSED_YEAR_MARKS_MESSAGE),
                ]);
            }

            if ($lockedExam->isLocked()) {
                throw ValidationException::withMessages([
                    'marks' => __(self::LOCKED_EXAM_MARKS_MESSAGE),
                ]);
            }

            $this->authorizeLockedActor($actor, $school->id, 'enterMarks', [$lockedExam, $lockedSection, $lockedPaper]);

            $sheet = $this->resolveMarksSheet->handle($lockedSection, $lockedPaper);
            $changes = $this->changedCells($sheet, $lockedPaper, $entries, $loadedCells);

            if ($changes === []) {
                return 0;
            }

            $this->writeChanges($school->id, $changes);

            activity('exam')
                ->causedBy($actor)
                ->performedOn($lockedPaper)
                ->event('exam_marks_saved')
                ->withProperties([
                    'exam_id' => $lockedExam->id,
                    'section_id' => $lockedSection->id,
                    'changes' => $this->changeLog($changes),
                ])
                ->log('Exam marks saved');

            return count($changes);
        });
    }

    /**
     * Validate the typed cells against the sheet as saved now, returning the cells to write.
     *
     * @param  array<array-key, mixed>  $entries
     * @param  array<array-key, mixed>  $loadedCells
     * @return list<CellChange>
     *
     * @throws ValidationException
     */
    private function changedCells(MarksSheet $sheet, ExamPaper $paper, array $entries, array $loadedCells): array
    {
        /** @var array<string, MarksSheetRow> $rowsById */
        $rowsById = [];

        foreach ($sheet->rows as $row) {
            $rowsById[$row->enrollmentId] = $row;
        }

        /** @var array<string, int> $maxMarksByComponent */
        $maxMarksByComponent = [];

        foreach ($paper->components as $component) {
            $maxMarksByComponent[$component->id] = $component->max_marks;
        }

        $changes = [];
        $cellErrors = [];
        $conflicts = [];
        $staleMessage = null;

        foreach ($entries as $enrollmentKey => $rowEntries) {
            $enrollmentId = (string) $enrollmentKey;

            if (! is_array($rowEntries)) {
                throw ValidationException::withMessages([
                    'marks' => __('The marks could not be read. Reload the page and try again.'),
                ]);
            }

            foreach ($rowEntries as $componentKey => $input) {
                $componentId = (string) $componentKey;
                $loadedCell = $this->loadedCell($loadedCells, $enrollmentId, $componentId);
                $typedCell = ExamMarkCell::normalize($input);

                if ($typedCell === $loadedCell) {
                    continue;
                }

                $row = $rowsById[$enrollmentId] ?? null;

                if (! $row instanceof MarksSheetRow) {
                    $staleMessage = __('The class list changed while you were editing. Check the marks, then save again.');

                    continue;
                }

                if (! array_key_exists($componentId, $maxMarksByComponent)) {
                    $staleMessage = __('This paper\'s parts changed while you were editing. Check the marks, then save again.');

                    continue;
                }

                $errorKey = "entries.{$enrollmentId}.{$componentId}";

                if ($typedCell === null) {
                    $cellErrors[$errorKey] = __('Enter marks, AB, or EX.');

                    continue;
                }

                $maxMarks = $maxMarksByComponent[$componentId];

                if (ExamMarkCell::status($typedCell) === ExamMarkStatus::Present && (float) $typedCell > $maxMarks) {
                    $cellErrors[$errorKey] = __('Marks cannot be more than :max.', ['max' => $maxMarks]);

                    continue;
                }

                $savedCell = $row->cells[$componentId] ?? ExamMarkCell::BLANK;

                if ($savedCell === $typedCell) {
                    continue;
                }

                if ($savedCell !== $loadedCell) {
                    $conflicts[$errorKey] = __('Changed to :value by someone else while you were editing.', [
                        'value' => ExamMarkCell::describe($savedCell),
                    ]);

                    continue;
                }

                $changes[] = [
                    'enrollment_id' => $enrollmentId,
                    'component_id' => $componentId,
                    'mark_id' => $row->markIds[$componentId] ?? null,
                    'from' => $savedCell,
                    'to' => $typedCell,
                ];
            }
        }

        if ($staleMessage !== null) {
            throw ValidationException::withMessages(['version' => $staleMessage]);
        }

        if ($cellErrors !== []) {
            throw ValidationException::withMessages($cellErrors);
        }

        if ($conflicts !== []) {
            throw ValidationException::withMessages([
                'version' => __('Someone else changed some of these marks while you were editing. Check the highlighted marks, then save again to keep yours.'),
                ...$conflicts,
            ]);
        }

        return $changes;
    }

    /**
     * Get the canonical cell the grid loaded, reading anything missing or unreadable as blank.
     *
     * @param  array<array-key, mixed>  $loadedCells
     */
    private function loadedCell(array $loadedCells, string $enrollmentId, string $componentId): string
    {
        $rowCells = $loadedCells[$enrollmentId] ?? null;

        return ExamMarkCell::normalize(is_array($rowCells) ? ($rowCells[$componentId] ?? null) : null) ?? ExamMarkCell::BLANK;
    }

    /**
     * Write the changed cells in bulk: upsert marks, absences, and exemptions, and delete cleared cells.
     *
     * @param  list<CellChange>  $changes
     */
    private function writeChanges(string $schoolId, array $changes): void
    {
        $now = CarbonImmutable::now()->format('Y-m-d H:i:s');
        $upsertRows = [];
        $deleteIds = [];

        foreach ($changes as $change) {
            $status = ExamMarkCell::status($change['to']);

            if (! $status instanceof ExamMarkStatus) {
                if ($change['mark_id'] !== null) {
                    $deleteIds[] = $change['mark_id'];
                }

                continue;
            }

            $upsertRows[] = [
                'id' => $change['mark_id'] ?? strtolower((string) Str::ulid()),
                'school_id' => $schoolId,
                'exam_paper_component_id' => $change['component_id'],
                'enrollment_id' => $change['enrollment_id'],
                'status' => $status->value,
                'marks' => ExamMarkCell::marks($change['to']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($deleteIds, self::WRITE_CHUNK_SIZE) as $chunk) {
            DB::table('exam_marks')
                ->where('school_id', $schoolId)
                ->whereIn('id', $chunk)
                ->delete();
        }

        foreach (array_chunk($upsertRows, self::WRITE_CHUNK_SIZE) as $chunk) {
            DB::table('exam_marks')->upsert(
                $chunk,
                ['school_id', 'exam_paper_component_id', 'enrollment_id'],
                ['status', 'marks', 'updated_at'],
            );
        }
    }

    /**
     * Group the changes for the activity log: enrollment ULID => paper part ULID => [from, to].
     *
     * @param  list<CellChange>  $changes
     * @return array<string, array<string, array{0: string, 1: string}>>
     */
    private function changeLog(array $changes): array
    {
        $log = [];

        foreach ($changes as $change) {
            $log[$change['enrollment_id']][$change['component_id']] = [$change['from'], $change['to']];
        }

        return $log;
    }
}
