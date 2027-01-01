<?php

namespace App\Actions\Exams;

use App\Actions\Exams\Concerns\InteractsWithExamActions;
use App\Actions\Exams\Concerns\ValidatesExamPaperPayload;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPaperComponent;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\CompactDecimal;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Add a paper to a class in an exam, or change a paper's date, pass marks, and parts.
 *
 * Once marks are entered, a part with marks cannot be removed and its maximum cannot drop below the highest mark.
 *
 * @phpstan-import-type ExamPaperInput from ValidatesExamPaperPayload
 * @phpstan-import-type ValidatedComponent from ValidatesExamPaperPayload
 */
class SaveExamPaper
{
    use InteractsWithExamActions, ValidatesExamPaperPayload;

    /**
     * Message shown when the paper changed in another session since the modal opened.
     */
    public const string STALE_PAPER_MESSAGE = 'This paper was changed in another session. Reopen it and try again.';

    /**
     * Authorize, lock the year, exam, class, and paper, validate, and save the paper with its parts.
     *
     * @param  ExamPaperInput  $input
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Exam $exam, ExamClass $examClass, ?ExamPaper $paper, array $input): ExamPaper
    {
        $school = CurrentSchool::getOrFail();

        // Enforce manageAny (403) before tenant ownership (404) to prevent ID enumeration.
        $this->authorizeForSchool($actor, $school->id, 'manageAny', Exam::class);

        if (
            $exam->school_id !== $school->id
            || $examClass->school_id !== $school->id
            || $examClass->exam_id !== $exam->id
            || ($paper instanceof ExamPaper && ($paper->school_id !== $school->id || $paper->exam_class_id !== $examClass->id))
        ) {
            throw (new ModelNotFoundException)->setModel(ExamPaper::class, [$paper?->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $exam);

        try {
            $savedPaper = $this->transactionWithBackoff(function () use ($actor, $school, $exam, $examClass, $paper, $input): ExamPaper {
                ['year' => $lockedYear, 'exam' => $lockedExam] = $this->lockYearAndExam($school->id, $exam);
                $lockedClass = $this->lockExamClass($school->id, $lockedExam->id, $examClass->id);
                $lockedPaper = $paper instanceof ExamPaper ? $this->lockPaper($school->id, $lockedClass->id, $paper->id) : null;
                $this->authorizeLockedActor($actor, $school->id, 'update', $lockedExam);

                $this->ensureYearOpen($lockedYear);
                $this->ensureExamUnlocked($lockedExam);

                if ($lockedPaper instanceof ExamPaper) {
                    $expectedVersion = $input['expected_version'] ?? null;

                    if (! is_string($expectedVersion) || ! hash_equals($lockedPaper->versionToken(), $expectedVersion)) {
                        throw ValidationException::withMessages([
                            'paper' => __(self::STALE_PAPER_MESSAGE),
                        ]);
                    }
                }

                if (! $lockedPaper instanceof ExamPaper) {
                    $subject = $this->validateNewPaperSubject($input['subject_id'] ?? null, $school->id);

                    $subjectTaken = ExamPaper::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $school->id)
                        ->where('exam_class_id', $lockedClass->id)
                        ->where('subject_id', $subject->id)
                        ->exists();

                    if ($subjectTaken) {
                        throw ValidationException::withMessages([
                            'subject_id' => __('This class already has a paper for this subject.'),
                        ]);
                    }

                    $details = $this->validatePaperDetails($input, $lockedYear, null);

                    return $this->createPaper($actor, $lockedExam, $lockedClass, $subject->id, $details);
                }

                $details = $this->validatePaperDetails($input, $lockedYear, $lockedPaper);
                $this->updatePaper($actor, $lockedPaper, $details);

                return $lockedPaper;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->translateUniqueConstraintViolation($exception);
        }

        return $savedPaper->refresh()->load('components');
    }

    /**
     * Lock one of the class's papers for update, with its parts.
     *
     * @throws ModelNotFoundException<ExamPaper>
     */
    private function lockPaper(string $schoolId, string $examClassId, string $paperId): ExamPaper
    {
        return ExamPaper::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('exam_class_id', $examClassId)
            ->whereKey($paperId)
            ->lockForUpdate()
            ->with(['components' => static fn ($query) => $query->withoutGlobalScope(SchoolScope::class)])
            ->firstOrFail();
    }

    /**
     * Create the paper and its parts, logged once with the parts.
     *
     * @param  array{exam_date: CarbonImmutable|null, pass_marks: int|null, components: list<ValidatedComponent>}  $details
     */
    private function createPaper(User $actor, Exam $exam, ExamClass $examClass, string $subjectId, array $details): ExamPaper
    {
        $paper = new ExamPaper([
            'academic_year_id' => $exam->academic_year_id,
            'exam_id' => $exam->id,
            'exam_class_id' => $examClass->id,
            'subject_id' => $subjectId,
            'exam_date' => $details['exam_date'],
            'pass_marks' => $details['pass_marks'],
        ]);
        $paper->school_id = $exam->school_id;

        $this->withoutModelLogging($paper, static function () use ($paper): void {
            $paper->save();
        });

        foreach ($details['components'] as $position => $component) {
            $this->createComponent($paper, $component, $position);
        }

        activity('exam')
            ->causedBy($actor)
            ->performedOn($paper)
            ->event('created')
            ->withProperties([
                'attributes' => [
                    'exam_id' => $paper->exam_id,
                    'exam_class_id' => $paper->exam_class_id,
                    'subject_id' => $paper->subject_id,
                    'exam_date' => $paper->exam_date?->toDateString(),
                    'pass_marks' => $paper->pass_marks,
                ],
                'components' => $this->componentSummary($details['components']),
            ])
            ->log('created');

        return $paper;
    }

    /**
     * Save the paper's changed date and pass marks, then apply the changed parts.
     *
     * @param  array{exam_date: CarbonImmutable|null, pass_marks: int|null, components: list<ValidatedComponent>}  $details
     *
     * @throws ValidationException
     */
    private function updatePaper(User $actor, ExamPaper $paper, array $details): void
    {
        $existingComponents = $paper->components->keyBy('id');

        $oldSummary = [];

        foreach ($paper->components as $existingComponent) {
            $oldSummary[] = [
                'name' => $existingComponent->name,
                'max_marks' => $existingComponent->max_marks,
                'pass_marks' => $existingComponent->pass_marks,
            ];
        }

        $newSummary = $this->componentSummary($details['components']);
        $componentsChanged = $oldSummary !== $newSummary;

        $keptIds = [];

        foreach ($details['components'] as $component) {
            if ($component['id'] !== null) {
                $keptIds[] = $component['id'];
            }
        }

        $removedComponents = $existingComponents->reject(static fn (ExamPaperComponent $component): bool => in_array($component->id, $keptIds, true));

        if ($componentsChanged) {
            $this->ensureMarksStillFit($paper, $details['components'], array_values($removedComponents->keys()->all()));
        }

        $paper->fill([
            'exam_date' => $details['exam_date'],
            'pass_marks' => $details['pass_marks'],
        ]);

        if ($paper->isDirty()) {
            $paper->save();
        }

        if (! $componentsChanged) {
            return;
        }

        foreach ($removedComponents as $removedComponent) {
            $removedComponent->delete();
        }

        // Park renamed parts under unique temporary names first, so swapping two names never trips the unique key.
        foreach ($details['components'] as $component) {
            $existingComponent = $component['id'] !== null ? $existingComponents->get($component['id']) : null;

            if ($existingComponent instanceof ExamPaperComponent && $existingComponent->name !== $component['name']) {
                $existingComponent->name = '~'.$existingComponent->id;
                $existingComponent->save();
            }
        }

        foreach ($details['components'] as $position => $component) {
            $existingComponent = $component['id'] !== null ? $existingComponents->get($component['id']) : null;

            if ($existingComponent instanceof ExamPaperComponent) {
                $existingComponent->fill([
                    'name' => $component['name'],
                    'max_marks' => $component['max_marks'],
                    'pass_marks' => $component['pass_marks'],
                    'sort_order' => $position,
                ]);

                if ($existingComponent->isDirty()) {
                    $existingComponent->save();
                }

                continue;
            }

            $this->createComponent($paper, $component, $position);
        }

        $paper->touch();
        $paper->unsetRelation('components');

        activity('exam')
            ->causedBy($actor)
            ->performedOn($paper)
            ->event('exam_paper_components_changed')
            ->withProperties([
                'old_components' => $oldSummary,
                'new_components' => $newSummary,
            ])
            ->log('Paper parts changed');
    }

    /**
     * Reject removing a part that has marks, or lowering a part's maximum below a mark already entered.
     *
     * @param  list<ValidatedComponent>  $components
     * @param  list<string>  $removedComponentIds
     *
     * @throws ValidationException
     */
    private function ensureMarksStillFit(ExamPaper $paper, array $components, array $removedComponentIds): void
    {
        $existingIds = $paper->components->pluck('id')->all();

        if ($existingIds === []) {
            return;
        }

        /** @var array<string, string|null> $highestMarks Absent and exempt rows count as entered marks with no value. */
        $highestMarks = ExamMark::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $paper->school_id)
            ->whereIn('exam_paper_component_id', $existingIds)
            ->groupBy('exam_paper_component_id')
            ->selectRaw('exam_paper_component_id, MAX(marks) as highest_marks')
            ->toBase()
            ->pluck('highest_marks', 'exam_paper_component_id')
            ->all();

        foreach ($removedComponentIds as $removedComponentId) {
            if (array_key_exists($removedComponentId, $highestMarks)) {
                $name = $paper->components->firstWhere('id', $removedComponentId)->name ?? '';

                throw ValidationException::withMessages([
                    'components' => __('Marks have been entered for :name, so it cannot be removed.', ['name' => $name]),
                ]);
            }
        }

        foreach ($components as $position => $component) {
            $highestMark = $component['id'] !== null ? ($highestMarks[$component['id']] ?? null) : null;

            if ($highestMark !== null && (float) $highestMark > $component['max_marks']) {
                throw ValidationException::withMessages([
                    "components.{$position}.max_marks" => __('A student already has :marks marks here, so the maximum cannot be lower.', ['marks' => CompactDecimal::format($highestMark)]),
                ]);
            }
        }
    }

    /**
     * Create one part of a paper.
     *
     * @param  ValidatedComponent  $details
     */
    private function createComponent(ExamPaper $paper, array $details, int $position): void
    {
        $component = new ExamPaperComponent([
            'exam_paper_id' => $paper->id,
            'name' => $details['name'],
            'max_marks' => $details['max_marks'],
            'pass_marks' => $details['pass_marks'],
            'sort_order' => $position,
        ]);
        $component->school_id = $paper->school_id;
        $component->save();
    }

    /**
     * Get the parts' names, maximum marks, and pass marks in order, for comparison and the activity log.
     *
     * @param  list<ValidatedComponent>  $components
     * @return list<array{name: string, max_marks: int, pass_marks: int|null}>
     */
    private function componentSummary(array $components): array
    {
        return array_map(static fn (array $component): array => [
            'name' => $component['name'],
            'max_marks' => $component['max_marks'],
            'pass_marks' => $component['pass_marks'],
        ], $components);
    }
}
