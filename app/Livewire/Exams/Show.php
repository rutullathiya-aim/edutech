<?php

namespace App\Livewire\Exams;

use App\Actions\Exams\AddExamClasses;
use App\Actions\Exams\DeleteExam;
use App\Actions\Exams\DeleteExamPaper;
use App\Actions\Exams\LockExam;
use App\Actions\Exams\RemoveExamClass;
use App\Actions\Exams\UnlockExam;
use App\Actions\Exams\UpdateExamClassScale;
use App\Enums\SchoolClassStatus;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamPaper;
use App\Models\GradeScale;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Queries\ExamMarksProgressQuery;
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
 * One exam's page: its classes, each class's grade scale, the papers each class writes, each section's marks progress
 * and results, and locking the exam once its marks are final.
 *
 * @property-read Exam $exam
 * @property-read Collection<int, ExamClass> $examClasses
 * @property-read Collection<int, GradeScale> $gradeScales
 * @property-read Collection<int, SchoolClass> $addableClassOptions
 * @property-read array<string, list<Section>> $sectionsByClass
 * @property-read array<string, array<string, array{entered: int, total: int}>> $marksProgress
 * @property-read bool $hasMissingMarks
 * @property-read bool $canManage
 * @property-read bool $canChangeLock
 * @property-read bool $isEditable
 */
class Show extends Component
{
    #[Locked]
    public string $examId = '';

    /** Class ULIDs picked in the add classes modal. */
    public mixed $addClassIds = [];

    /** Whether the add classes modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showAddClassesModal = false;

    /** Server-locked ULID of the exam class targeted for removal. */
    #[Locked]
    public ?string $removingClassId = null;

    /** Server-locked name of the class targeted for removal. */
    #[Locked]
    public ?string $removingClassName = null;

    /** Whether the remove class confirmation is visible. */
    public bool $showRemoveClassModal = false;

    /** Server-locked ULID of the paper targeted for deletion. */
    #[Locked]
    public ?string $deletingPaperId = null;

    /** Server-locked label of the paper targeted for deletion. */
    #[Locked]
    public ?string $deletingPaperLabel = null;

    /** Server-locked optimistic-concurrency token checked on paper deletion. */
    #[Locked]
    public ?string $deletingPaperVersion = null;

    /** Whether the delete paper confirmation is visible. */
    public bool $showDeletePaperModal = false;

    /** Server-locked optimistic-concurrency token checked on exam deletion. */
    #[Locked]
    public ?string $deletingExamVersion = null;

    /** Whether the delete exam confirmation is visible. */
    public bool $showDeleteExamModal = false;

    /** Server-locked optimistic-concurrency token checked when locking or unlocking the exam. */
    #[Locked]
    public ?string $lockChangeVersion = null;

    /** Whether the lock exam confirmation is visible. */
    public bool $showLockExamModal = false;

    /** Whether the unlock exam confirmation is visible. */
    public bool $showUnlockExamModal = false;

    /**
     * Re-authorize exam setup access on every Livewire request (403 before 404).
     */
    public function boot(): void
    {
        $this->authorize('viewSetup', Exam::class);

        if ($this->examId !== '' && ! Str::isUlid($this->examId)) {
            abort(404);
        }
    }

    /**
     * Mount the page for the requested exam, aborting 404 for IDs outside the current school.
     *
     * Accepts an Exam|string union so Livewire skips implicit route-model binding and viewSetup (403) runs first.
     */
    public function mount(Exam|string $exam): void
    {
        $examId = $exam instanceof Exam ? $exam->id : trim($exam);

        if (! Str::isUlid($examId)) {
            abort(404);
        }

        $this->examId = $examId;

        // Resolve now so an exam outside the current school is a 404 before the first render.
        abort_unless($this->exam->exists, 404);
    }

    /**
     * Re-read the exam after a modal saved, or found the exam changed elsewhere.
     */
    #[On(ExamFormModal::CHANGED_EVENT)]
    #[On(ExamPaperFormModal::CHANGED_EVENT)]
    public function refreshExam(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Switch the grade scale one class's results use.
     */
    public function updateClassScale(mixed $examClassId, mixed $gradeScaleId, UpdateExamClassScale $updateExamClassScale): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', Exam::class);

        try {
            $examClass = $this->findExamClassOrFail($examClassId);
            $updateExamClassScale->handle($actor, $this->exam, $examClass, $gradeScaleId);
        } catch (ModelNotFoundException) {
            $this->failWith(__('This class is no longer in the exam.'));

            return;
        } catch (ValidationException $exception) {
            $this->failWith($this->firstError($exception, __('Unable to change the grade scale.')));

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Grade scale changed.'));
    }

    /**
     * Open the modal to add more classes.
     */
    public function openAddClasses(): void
    {
        $this->authorize('update', $this->exam);

        if (! $this->isEditable) {
            $this->failWith($this->notEditableMessage());

            return;
        }

        $this->resetValidation();
        $this->addClassIds = [];
        $this->showAddClassesModal = true;
    }

    /**
     * Clear the add classes modal when it closes.
     */
    public function updatedShowAddClassesModal(mixed $value): void
    {
        if ($value !== true || ! $this->isEditable) {
            $this->addClassIds = [];
            $this->showAddClassesModal = false;
            $this->resetValidation();
        }
    }

    /**
     * Add the picked classes to the exam with the default grade scale.
     */
    public function addClasses(AddExamClasses $addExamClasses): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', Exam::class);
        $this->resetValidation();

        try {
            $addedClasses = $addExamClasses->handle($actor, $this->exam, $this->addClassIds);
        } catch (AuthorizationException) {
            $this->showAddClassesModal = false;
            $this->failWith(__('You no longer have permission to change this exam.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (array_key_exists('academic_year_id', $errors) || array_key_exists('exam', $errors)) {
                $this->showAddClassesModal = false;
                $this->failWith($this->firstError($exception, $this->notEditableMessage()));

                return;
            }

            $this->setErrorBag($exception->validator->errors());

            return;
        }

        $this->addClassIds = [];
        $this->showAddClassesModal = false;
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: trans_choice(':count class added.|:count classes added.', count($addedClasses), ['count' => count($addedClasses)]));
    }

    /**
     * Open the confirmation before removing a class and its papers from the exam.
     */
    public function confirmRemoveClass(mixed $examClassId): void
    {
        $this->authorize('manageAny', Exam::class);

        $examClass = $this->findExamClassOrFail($examClassId);
        $this->authorize('update', $this->exam);

        $this->removingClassId = $examClass->id;
        $this->removingClassName = $examClass->schoolClass->name;
        $this->showRemoveClassModal = true;
    }

    /**
     * Clear the remove class confirmation when it closes.
     */
    public function updatedShowRemoveClassModal(mixed $value): void
    {
        if ($value !== true || $this->removingClassId === null) {
            $this->resetRemoveClassModal();
        }
    }

    /**
     * Remove the class targeted by the confirmation.
     */
    public function removeClass(RemoveExamClass $removeExamClass): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', Exam::class);

        if ($this->removingClassId === null) {
            $this->resetRemoveClassModal();

            return;
        }

        try {
            $examClass = $this->findExamClassOrFail($this->removingClassId);
            $removeExamClass->handle($actor, $this->exam, $examClass);
        } catch (ModelNotFoundException) {
            $this->resetRemoveClassModal();
            $this->failWith(__('This class is no longer in the exam.'));

            return;
        } catch (ValidationException $exception) {
            $this->resetRemoveClassModal();
            $this->failWith($this->firstError($exception, __('Unable to remove the class.')));

            return;
        }

        $this->resetRemoveClassModal();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Class removed from the exam.'));
    }

    /**
     * Open the confirmation before deleting a paper.
     */
    public function confirmDeletePaper(mixed $paperId): void
    {
        $this->authorize('manageAny', Exam::class);

        $paper = $this->findPaperOrFail($paperId);
        $this->authorize('update', $this->exam);

        $this->deletingPaperId = $paper->id;
        $this->deletingPaperLabel = "{$paper->subject->name} ({$paper->examClass->schoolClass->name})";
        $this->deletingPaperVersion = $paper->versionToken();
        $this->showDeletePaperModal = true;
    }

    /**
     * Clear the delete paper confirmation when it closes.
     */
    public function updatedShowDeletePaperModal(mixed $value): void
    {
        if ($value !== true || $this->deletingPaperId === null) {
            $this->resetDeletePaperModal();
        }
    }

    /**
     * Delete the paper targeted by the confirmation.
     */
    public function deletePaper(DeleteExamPaper $deleteExamPaper): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', Exam::class);

        if ($this->deletingPaperId === null) {
            $this->resetDeletePaperModal();

            return;
        }

        try {
            $paper = $this->findPaperOrFail($this->deletingPaperId);
            $deleteExamPaper->handle($actor, $this->exam, $paper, $this->deletingPaperVersion);
        } catch (ModelNotFoundException) {
            $this->resetDeletePaperModal();
            $this->failWith(__('This paper no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $this->resetDeletePaperModal();
            $this->failWith($this->firstError($exception, __('Unable to delete the paper.')));

            return;
        }

        $this->resetDeletePaperModal();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Paper deleted.'));
    }

    /**
     * Open the confirmation before deleting the whole exam.
     */
    public function confirmDeleteExam(): void
    {
        $this->authorize('manageAny', Exam::class);
        $this->authorize('delete', $this->exam);

        $this->deletingExamVersion = $this->exam->versionToken();
        $this->showDeleteExamModal = true;
    }

    /**
     * Clear the delete exam confirmation when it closes.
     */
    public function updatedShowDeleteExamModal(mixed $value): void
    {
        if ($value !== true || $this->deletingExamVersion === null) {
            $this->deletingExamVersion = null;
            $this->showDeleteExamModal = false;
        }
    }

    /**
     * Delete the exam and go back to the exams list.
     */
    public function deleteExam(DeleteExam $deleteExam): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', Exam::class);

        try {
            $deleteExam->handle($actor, $this->exam, $this->deletingExamVersion);
        } catch (ValidationException $exception) {
            $this->deletingExamVersion = null;
            $this->showDeleteExamModal = false;
            $this->failWith($this->firstError($exception, __('Unable to delete the exam.')));

            return;
        }

        Flux::toast(variant: 'success', text: __('Exam deleted.'));

        $this->redirectRoute('exams.index', ['school' => CurrentSchool::idOrFail()], navigate: true);
    }

    /**
     * Open the confirmation before locking the exam's marks as final.
     */
    public function confirmLockExam(): void
    {
        $this->authorize('manageAny', Exam::class);
        $this->authorize('update', $this->exam);

        if (! $this->canChangeLock || $this->exam->isLocked()) {
            $this->failWith($this->exam->isLocked() ? __(LockExam::ALREADY_LOCKED_MESSAGE) : $this->notEditableMessage());

            return;
        }

        $this->lockChangeVersion = $this->exam->versionToken();
        $this->showLockExamModal = true;
    }

    /**
     * Clear the lock exam confirmation when it closes.
     */
    public function updatedShowLockExamModal(mixed $value): void
    {
        if ($value !== true || $this->lockChangeVersion === null) {
            $this->resetLockModals();
        }
    }

    /**
     * Lock the exam targeted by the confirmation.
     */
    public function lockExam(LockExam $lockExam): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', Exam::class);

        if ($this->lockChangeVersion === null) {
            $this->resetLockModals();

            return;
        }

        try {
            $lockExam->handle($actor, $this->exam, $this->lockChangeVersion);
        } catch (AuthorizationException) {
            $this->resetLockModals();
            $this->failWith(__('You no longer have permission to change this exam.'));

            return;
        } catch (ValidationException $exception) {
            $this->resetLockModals();
            $this->failWith($this->firstError($exception, __('Unable to lock the exam.')));

            return;
        }

        $this->resetLockModals();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Exam locked. Its marks are final.'));
    }

    /**
     * Open the confirmation before unlocking the exam so its marks can change again.
     */
    public function confirmUnlockExam(): void
    {
        $this->authorize('manageAny', Exam::class);
        $this->authorize('update', $this->exam);

        if (! $this->canChangeLock || ! $this->exam->isLocked()) {
            $this->failWith($this->exam->isLocked() ? $this->notEditableMessage() : __(UnlockExam::NOT_LOCKED_MESSAGE));

            return;
        }

        $this->lockChangeVersion = $this->exam->versionToken();
        $this->showUnlockExamModal = true;
    }

    /**
     * Clear the unlock exam confirmation when it closes.
     */
    public function updatedShowUnlockExamModal(mixed $value): void
    {
        if ($value !== true || $this->lockChangeVersion === null) {
            $this->resetLockModals();
        }
    }

    /**
     * Unlock the exam targeted by the confirmation.
     */
    public function unlockExam(UnlockExam $unlockExam): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', Exam::class);

        if ($this->lockChangeVersion === null) {
            $this->resetLockModals();

            return;
        }

        try {
            $unlockExam->handle($actor, $this->exam, $this->lockChangeVersion);
        } catch (AuthorizationException) {
            $this->resetLockModals();
            $this->failWith(__('You no longer have permission to change this exam.'));

            return;
        } catch (ValidationException $exception) {
            $this->resetLockModals();
            $this->failWith($this->firstError($exception, __('Unable to unlock the exam.')));

            return;
        }

        $this->resetLockModals();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Exam unlocked. Its marks can change again.'));
    }

    /**
     * Load the exam with its year, classes, grade scales, papers, subjects, and parts.
     */
    #[Computed]
    public function exam(): Exam
    {
        return Exam::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($this->examId)
            ->with([
                'academicYear:id,school_id,name,starts_on,ends_on,closed_at',
                'lockedBy:id,name',
                'examClasses.schoolClass:id,school_id,name,sort_order',
                'examClasses.gradeScale:id,school_id,name',
                'examClasses.papers' => static fn ($query) => $query->orderByRaw('exam_date IS NULL')->orderBy('exam_date')->orderBy('created_at'),
                'examClasses.papers.subject:id,school_id,name,code',
                'examClasses.papers.components',
            ])
            ->firstOrFail();
    }

    /**
     * Get the exam's classes in class order.
     *
     * @return Collection<int, ExamClass>
     */
    #[Computed]
    public function examClasses(): Collection
    {
        return $this->exam->examClassesInClassOrder();
    }

    /**
     * Get the school's grade scales for the per-class scale picker, default first.
     *
     * @return Collection<int, GradeScale>
     */
    #[Computed]
    public function gradeScales(): Collection
    {
        return GradeScale::query()->ordered()->get(['id', 'school_id', 'name', 'is_default']);
    }

    /**
     * Get the classes that can still be added: active classes with a section in the exam's year, not yet in the exam.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function addableClassOptions(): Collection
    {
        $academicYearId = $this->exam->academic_year_id;
        $existingClassIds = $this->exam->examClasses->pluck('class_id')->all();

        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'sort_order'])
            ->where('status', SchoolClassStatus::Active->value)
            ->whereHas('sections', static fn ($query) => $query->where('academic_year_id', $academicYearId))
            ->whereNotIn('id', $existingClassIds)
            ->ordered()
            ->get();
    }

    /**
     * Get the exam year's sections of each class in the exam, in name order.
     *
     * @return array<string, list<Section>> Class ULID => sections
     */
    #[Computed]
    public function sectionsByClass(): array
    {
        $sections = Section::query()
            ->where('academic_year_id', $this->exam->academic_year_id)
            ->whereIn('class_id', $this->exam->examClasses->pluck('class_id')->all())
            ->ordered()
            ->get(['id', 'school_id', 'academic_year_id', 'class_id', 'name']);

        $sectionsByClass = [];

        foreach ($sections as $section) {
            $sectionsByClass[$section->class_id][] = $section;
        }

        return $sectionsByClass;
    }

    /**
     * Count how many students have their marks entered, for every section and paper of the exam.
     *
     * @return array<string, array<string, array{entered: int, total: int}>> Section ULID => paper ULID => counts
     */
    #[Computed]
    public function marksProgress(): array
    {
        $pairs = [];

        foreach ($this->exam->examClasses as $examClass) {
            foreach ($this->sectionsByClass[$examClass->class_id] ?? [] as $section) {
                foreach ($examClass->papers as $paper) {
                    $pairs[] = ['section_id' => $section->id, 'paper_id' => $paper->id];
                }
            }
        }

        return app(ExamMarksProgressQuery::class)->forPairs($this->exam->school_id, $pairs);
    }

    /**
     * Determine whether any section still has students without marks in one of the exam's papers.
     */
    #[Computed]
    public function hasMissingMarks(): bool
    {
        foreach ($this->marksProgress as $paperCounts) {
            foreach ($paperCounts as $counts) {
                if ($counts['entered'] < $counts['total']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Determine whether the current user may change this exam's setup.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('update', $this->exam) ?? false;
    }

    /**
     * Determine whether the exam can be locked or unlocked right now: the user may manage it and its year is open.
     */
    #[Computed]
    public function canChangeLock(): bool
    {
        return $this->canManage && ! $this->exam->academicYear->isClosed();
    }

    /**
     * Determine whether the setup can change right now: the user may manage it, it is unlocked, and its year is open.
     */
    #[Computed]
    public function isEditable(): bool
    {
        return $this->canManage && ! $this->exam->isLocked() && ! $this->exam->academicYear->isClosed();
    }

    /**
     * Render the exam page.
     */
    public function render(): View
    {
        return view('livewire.exams.show')->title($this->exam->name);
    }

    /**
     * Invalidate all cached computed properties after the exam changed.
     */
    private function clearComputedCaches(): void
    {
        unset(
            $this->exam,
            $this->examClasses,
            $this->gradeScales,
            $this->addableClassOptions,
            $this->sectionsByClass,
            $this->marksProgress,
            $this->hasMissingMarks,
            $this->canManage,
            $this->canChangeLock,
            $this->isEditable,
        );
    }

    /**
     * Explain why the setup cannot change right now.
     */
    private function notEditableMessage(): string
    {
        if ($this->exam->academicYear->isClosed()) {
            return __(DeleteExam::CLOSED_YEAR_MESSAGE);
        }

        if ($this->exam->isLocked()) {
            return __(DeleteExam::LOCKED_EXAM_MESSAGE);
        }

        return __('You do not have permission to change this exam.');
    }

    /**
     * Re-read the page and show an error toast.
     */
    private function failWith(string $message): void
    {
        $this->clearComputedCaches();
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Get the first validation message of a failed action.
     */
    private function firstError(ValidationException $exception, string $fallback): string
    {
        $message = collect($exception->errors())->flatten()->first();

        return is_string($message) ? $message : $fallback;
    }

    /**
     * Reset the remove class confirmation.
     */
    private function resetRemoveClassModal(): void
    {
        $this->reset(['removingClassId', 'removingClassName']);
        $this->showRemoveClassModal = false;
    }

    /**
     * Reset the delete paper confirmation.
     */
    private function resetDeletePaperModal(): void
    {
        $this->reset(['deletingPaperId', 'deletingPaperLabel', 'deletingPaperVersion']);
        $this->showDeletePaperModal = false;
    }

    /**
     * Reset the lock and unlock confirmations.
     */
    private function resetLockModals(): void
    {
        $this->lockChangeVersion = null;
        $this->showLockExamModal = false;
        $this->showUnlockExamModal = false;
    }

    /**
     * Get the signed-in user or abort.
     */
    private function actorOrFail(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Resolve one of this exam's classes or abort cleanly for tampered input.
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
            ->with('schoolClass:id,school_id,name')
            ->firstOrFail();
    }

    /**
     * Resolve one of this exam's papers, with its subject, class, and parts, or abort cleanly for tampered input.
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
            ->with(['subject:id,school_id,name', 'examClass.schoolClass:id,school_id,name', 'components'])
            ->firstOrFail();
    }
}
