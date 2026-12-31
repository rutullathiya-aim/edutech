<?php

namespace App\Livewire\Exams;

use App\Actions\Exams\SaveExamPaper;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamPaper;
use App\Models\ExamPaperComponent;
use App\Models\Scopes\SchoolScope;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Add and edit modal for one exam's papers, embedded by the exam page.
 *
 * The page opens it with OPEN_CREATE_EVENT for a class and OPEN_EDIT_EVENT for a paper, and re-reads on CHANGED_EVENT.
 *
 * @property-read Collection<int, Subject> $subjectOptions
 * @property-read bool $canAddComponent
 * @property-read bool $canRemoveComponent
 */
class ExamPaperFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a paper, with an `examClassId` parameter.
     */
    public const string OPEN_CREATE_EVENT = 'open-exam-paper-create';

    /**
     * Browser event that opens the modal to edit a paper, with a `paperId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-exam-paper-edit';

    /**
     * Browser event dispatched when a paper changed, or a save found the exam changed elsewhere.
     */
    public const string CHANGED_EVENT = 'exam-papers-changed';

    /**
     * Pass marks suggested for a new paper out of 100, following the common 33% pass mark.
     */
    private const string DEFAULT_PASS_MARKS = '33';

    /** Server-locked ULID of the exam whose papers this modal edits. */
    #[Locked]
    public string $examId = '';

    /** Server-locked ULID of the class the paper belongs to. */
    #[Locked]
    public ?string $examClassId = null;

    /** Server-locked name of the class the paper belongs to. */
    #[Locked]
    public ?string $classLabel = null;

    /** Server-locked ULID of the paper being edited, or null when adding. */
    #[Locked]
    public ?string $editingPaperId = null;

    /** Server-locked subject name of the paper being edited. */
    #[Locked]
    public ?string $editingSubjectName = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Server-locked first and last dates of the exam's academic year, for the date picker. */
    #[Locked]
    public ?string $yearStartsOn = null;

    #[Locked]
    public ?string $yearEndsOn = null;

    public mixed $subject_id = '';

    public mixed $exam_date = '';

    public mixed $pass_marks = '';

    /**
     * The paper's parts in order, each with an `id` (null for a new part), a `name`, `max_marks`, and optional `pass_marks`.
     */
    public mixed $components = [];

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize exam setup access on every Livewire request, like the host page.
     */
    public function boot(): void
    {
        $this->authorize('viewSetup', Exam::class);
    }

    /**
     * Bind the modal to the exam shown on the page.
     */
    public function mount(string $examId): void
    {
        if (! Str::isUlid($examId)) {
            abort(404);
        }

        $this->examId = $examId;
    }

    /**
     * Clear the form when the modal closes, or block a tampered client open that has no target.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || $this->examClassId === null) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add a paper to one of the exam's classes.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(mixed $examClassId): void
    {
        $this->authorize('manageAny', Exam::class);

        $examClass = $this->findExamClassOrFail($examClassId);
        $this->authorize('update', $examClass->exam);

        $this->resetForm();

        $this->fillContext($examClass);
        $this->components = [[
            'id' => null,
            'name' => ExamPaper::DEFAULT_COMPONENT_NAME,
            'max_marks' => '100',
            'pass_marks' => '',
        ]];
        $this->pass_marks = self::DEFAULT_PASS_MARKS;
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit one of the exam's papers.
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $paperId): void
    {
        $this->authorize('manageAny', Exam::class);

        $paper = $this->findPaperOrFail($paperId);
        $this->authorize('update', $paper->examClass->exam);

        $this->resetForm();

        $this->fillContext($paper->examClass);
        $this->editingPaperId = $paper->id;
        $this->editingSubjectName = $paper->subject->name;
        $this->editingVersion = $paper->versionToken();
        $this->exam_date = $paper->exam_date?->toDateString() ?? '';
        $this->pass_marks = $paper->pass_marks !== null ? (string) $paper->pass_marks : '';
        $this->components = $paper->components
            ->map(static fn (ExamPaperComponent $component): array => [
                'id' => $component->id,
                'name' => $component->name,
                'max_marks' => (string) $component->max_marks,
                'pass_marks' => $component->pass_marks !== null ? (string) $component->pass_marks : '',
            ])
            ->values()
            ->all();
        $this->showFormModal = true;
    }

    /**
     * Add an empty part at the end.
     */
    public function addComponent(): void
    {
        if (! $this->canAddComponent) {
            return;
        }

        $rows = $this->componentRows();
        $rows[] = ['id' => null, 'name' => '', 'max_marks' => '', 'pass_marks' => ''];

        $this->components = $rows;
    }

    /**
     * Remove a part.
     */
    public function removeComponent(mixed $index): void
    {
        $rows = $this->componentRows();

        if (! $this->canRemoveComponent || ! is_int($index) || ! array_key_exists($index, $rows)) {
            return;
        }

        array_splice($rows, $index, 1);

        $this->components = $rows;
        $this->resetValidation();
    }

    /**
     * Split the paper into the common Theory 80 and Internal assessment 20, keeping existing parts' IDs in order.
     */
    public function useTheoryAndInternalSplit(): void
    {
        $rows = $this->componentRows();

        $this->components = [
            ['id' => $rows[0]['id'] ?? null, 'name' => __('Theory'), 'max_marks' => '80', 'pass_marks' => ''],
            ['id' => $rows[1]['id'] ?? null, 'name' => __('Internal assessment'), 'max_marks' => '20', 'pass_marks' => ''],
        ];
        $this->resetValidation();
    }

    /**
     * Save the paper through the action, which re-checks permission, the exam's state, and every field.
     */
    public function save(SaveExamPaper $saveExamPaper): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('manageAny', Exam::class);
        $this->resetValidation();

        if ($this->examClassId === null) {
            $this->resetForm();

            return;
        }

        try {
            $examClass = $this->findExamClassOrFail($this->examClassId);
            $paper = $this->editingPaperId !== null ? $this->findPaperOrFail($this->editingPaperId) : null;

            $saveExamPaper->handle($actor, $examClass->exam, $examClass, $paper, [
                'subject_id' => $this->subject_id,
                'exam_date' => $this->exam_date,
                'pass_marks' => $this->pass_marks,
                'components' => $this->components,
                'expected_version' => $this->editingVersion,
            ]);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change this exam.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This paper or class is no longer in the exam.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            foreach (['academic_year_id', 'exam', 'paper'] as $conflictKey) {
                $message = $errors[$conflictKey][0] ?? null;

                if (is_string($message)) {
                    $this->closeAfterConflict($message);

                    return;
                }
            }

            $this->setErrorBag($exception->validator->errors());

            return;
        }

        $isNewPaper = $this->editingPaperId === null;

        $this->resetForm();
        $this->dispatch(self::CHANGED_EVENT);
        Flux::toast(variant: 'success', text: $isNewPaper ? __('Paper added.') : __('Paper saved.'));
    }

    /**
     * Get the subjects a new paper can test: active scholastic subjects the class has no paper for yet.
     *
     * @return Collection<int, Subject>
     */
    #[Computed]
    public function subjectOptions(): Collection
    {
        if ($this->examClassId === null || $this->editingPaperId !== null) {
            return new Collection;
        }

        return Subject::query()
            ->select(['id', 'school_id', 'name', 'code'])
            ->where('status', SubjectStatus::Active->value)
            ->where('kind', SubjectKind::Scholastic->value)
            ->whereNotIn('id', ExamPaper::query()->where('exam_class_id', $this->examClassId)->select('subject_id'))
            ->ordered()
            ->get();
    }

    /**
     * Determine whether another part fits on the paper.
     */
    #[Computed]
    public function canAddComponent(): bool
    {
        return count($this->componentRows()) < ExamPaper::MAX_COMPONENTS;
    }

    /**
     * Determine whether a part may be removed, leaving at least one.
     */
    #[Computed]
    public function canRemoveComponent(): bool
    {
        return count($this->componentRows()) > 1;
    }

    /**
     * Render the paper modal.
     */
    public function render(): View
    {
        return view('livewire.exams.exam-paper-form-modal');
    }

    /**
     * Remember the class and the academic year's dates for the modal.
     */
    private function fillContext(ExamClass $examClass): void
    {
        $this->examClassId = $examClass->id;
        $this->classLabel = $examClass->schoolClass->name;
        $this->yearStartsOn = $examClass->exam->academicYear->starts_on->toDateString();
        $this->yearEndsOn = $examClass->exam->academicYear->ends_on->toDateString();
    }

    /**
     * Clear the form, targets, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset([
            'examClassId',
            'classLabel',
            'editingPaperId',
            'editingSubjectName',
            'editingVersion',
            'yearStartsOn',
            'yearEndsOn',
            'subject_id',
            'exam_date',
            'pass_marks',
            'components',
        ]);
        $this->resetValidation();
        $this->showFormModal = false;

        unset($this->subjectOptions, $this->canAddComponent, $this->canRemoveComponent);
    }

    /**
     * Close the modal, refresh the page, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Get the parts as a clean list, dropping anything a tampered client sent that is not a part.
     *
     * @return list<array{id: string|null, name: string, max_marks: string, pass_marks: string}>
     */
    private function componentRows(): array
    {
        if (! is_array($this->components)) {
            return [];
        }

        $rows = [];

        foreach ($this->components as $component) {
            if (! is_array($component)) {
                continue;
            }

            $id = $component['id'] ?? null;
            $name = $component['name'] ?? '';
            $maxMarks = $component['max_marks'] ?? '';
            $passMarks = $component['pass_marks'] ?? '';

            $rows[] = [
                'id' => is_string($id) && $id !== '' ? $id : null,
                'name' => is_string($name) ? $name : '',
                'max_marks' => is_string($maxMarks) || is_int($maxMarks) ? trim((string) $maxMarks) : '',
                'pass_marks' => is_string($passMarks) || is_int($passMarks) ? trim((string) $passMarks) : '',
            ];
        }

        return $rows;
    }

    /**
     * Resolve one of the exam's classes, with its exam, year, and class, or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<ExamClass>
     */
    private function findExamClassOrFail(mixed $examClassId): ExamClass
    {
        $trimmedId = is_string($examClassId) ? trim($examClassId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return ExamClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->where('exam_id', $this->examId)
            ->whereKey($trimmedId)
            ->with(['exam.academicYear', 'schoolClass:id,school_id,name'])
            ->firstOrFail();
    }

    /**
     * Resolve one of the exam's papers, with its class, subject, and parts, or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<ExamPaper>
     */
    private function findPaperOrFail(mixed $paperId): ExamPaper
    {
        $trimmedId = is_string($paperId) ? trim($paperId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return ExamPaper::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->where('exam_id', $this->examId)
            ->whereKey($trimmedId)
            ->with(['examClass.exam.academicYear', 'examClass.schoolClass:id,school_id,name', 'subject:id,school_id,name', 'components'])
            ->firstOrFail();
    }
}
