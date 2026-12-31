<?php

namespace App\Livewire\Exams;

use App\Actions\Exams\CreateExam;
use App\Actions\Exams\UpdateExam;
use App\Enums\ExamTerm;
use App\Enums\SchoolClassStatus;
use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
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
 * Add and edit modal for exams. Adding picks the classes and can copy papers from another exam;
 * editing changes only the name and term.
 *
 * @property-read Collection<int, SchoolClass> $classOptions
 * @property-read Collection<int, Exam> $copyOptions
 * @property-read list<ExamTerm> $termOptions
 */
class ExamFormModal extends Component
{
    /**
     * Browser event that opens the modal to add an exam, with an `academicYearId` parameter.
     */
    public const string OPEN_CREATE_EVENT = 'open-exam-create';

    /**
     * Browser event that opens the modal to edit an exam, with an `examId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-exam-edit';

    /**
     * Browser event dispatched when an exam changed, or a save found it changed elsewhere, so pages re-read it.
     */
    public const string CHANGED_EVENT = 'exams-changed';

    /** Server-locked academic year a new exam is added to. */
    #[Locked]
    public ?string $academicYearId = null;

    /** Server-locked ULID of the exam being edited, or null when adding. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public mixed $name = '';

    public mixed $term = '';

    /** Class ULIDs picked for a new exam. */
    public mixed $classIds = [];

    /** Exam ULID to copy papers from, or an empty string. */
    public mixed $copyFromExamId = '';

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
     * Clear the form when the modal closes, or block a tampered client open that has no authorized target.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || ($this->editingId === null && $this->academicYearId === null)) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add an exam to an open academic year.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(mixed $academicYearId): void
    {
        $this->authorize('create', Exam::class);

        $academicYear = $this->findSchoolYearOrFail($academicYearId);

        $this->resetForm();

        if ($academicYear->isClosed()) {
            Flux::toast(variant: 'danger', text: __(CreateExam::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->academicYearId = $academicYear->id;
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an exam in the current school, checking manageAny (403) before the ID (404).
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $examId): void
    {
        $this->authorize('manageAny', Exam::class);

        $exam = $this->findSchoolExamOrFail($examId);

        $this->authorize('update', $exam);

        $this->resetForm();

        $this->editingId = $exam->id;
        $this->editingVersion = $exam->versionToken();
        $this->name = $exam->name;
        $this->term = $exam->term->value ?? '';
        $this->showFormModal = true;
    }

    /**
     * Add or update the exam through the action, which re-checks permission, the year, and every field.
     */
    public function save(CreateExam $createExam, UpdateExam $updateExam): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->resetValidation();

        if ($this->editingId === null) {
            $this->createExam($actor, $createExam);

            return;
        }

        $this->updateExam($actor, $updateExam);
    }

    /**
     * Get the classes a new exam can cover: active classes with a section in the year, in class order.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function classOptions(): Collection
    {
        if ($this->academicYearId === null) {
            return new Collection;
        }

        $academicYearId = $this->academicYearId;

        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'sort_order'])
            ->where('status', SchoolClassStatus::Active->value)
            ->whereHas('sections', static fn ($query) => $query->where('academic_year_id', $academicYearId))
            ->ordered()
            ->get();
    }

    /**
     * Get the exams papers can be copied from, newest academic year first.
     *
     * @return Collection<int, Exam>
     */
    #[Computed]
    public function copyOptions(): Collection
    {
        if ($this->academicYearId === null) {
            return new Collection;
        }

        return Exam::query()
            ->select(['exams.id', 'exams.school_id', 'exams.academic_year_id', 'exams.name', 'exams.created_at'])
            ->join('academic_years', 'academic_years.id', '=', 'exams.academic_year_id')
            ->with('academicYear:id,school_id,name')
            ->whereHas('papers')
            ->orderByDesc('academic_years.starts_on')
            ->orderBy('exams.created_at')
            ->orderBy('exams.id')
            ->get();
    }

    /**
     * Get the term choices.
     *
     * @return list<ExamTerm>
     */
    #[Computed]
    public function termOptions(): array
    {
        return ExamTerm::cases();
    }

    /**
     * Render the exam modal.
     */
    public function render(): View
    {
        return view('livewire.exams.exam-form-modal');
    }

    /**
     * Add the exam and go to its page to set up papers.
     */
    private function createExam(User $actor, CreateExam $createExam): void
    {
        try {
            $exam = $createExam->handle($actor, [
                'academic_year_id' => $this->academicYearId,
                'name' => $this->name,
                'term' => $this->term,
                'class_ids' => $this->classIds,
                'copy_from_exam_id' => $this->copyFromExamId,
            ]);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add exams.'));

            return;
        } catch (ValidationException $exception) {
            if (array_key_exists('academic_year_id', $exception->errors())) {
                $this->closeAfterConflict(__(CreateExam::CLOSED_YEAR_MESSAGE));

                return;
            }

            $this->setErrorBag($exception->validator->errors());

            return;
        }

        $this->resetForm();
        Flux::toast(variant: 'success', text: __('Exam added. Now set up its papers.'));

        $this->redirectRoute('exams.show', ['school' => $exam->school_id, 'exam' => $exam->id], navigate: true);
    }

    /**
     * Save the edited exam's name and term.
     */
    private function updateExam(User $actor, UpdateExam $updateExam): void
    {
        try {
            $exam = $this->findSchoolExamOrFail($this->editingId);

            $updateExam->handle($actor, $exam, [
                'name' => $this->name,
                'term' => $this->term,
                'expected_version' => $this->editingVersion,
            ]);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this exam.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This exam no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            foreach (['academic_year_id', 'exam'] as $conflictKey) {
                $message = $errors[$conflictKey][0] ?? null;

                if (is_string($message)) {
                    $this->closeAfterConflict($message);

                    return;
                }
            }

            $this->setErrorBag($exception->validator->errors());

            return;
        }

        $this->resetForm();
        $this->dispatch(self::CHANGED_EVENT);
        Flux::toast(variant: 'success', text: __('Exam saved.'));
    }

    /**
     * Clear the form, target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset(['academicYearId', 'editingId', 'editingVersion', 'name', 'term', 'classIds', 'copyFromExamId']);
        $this->resetValidation();
        $this->showFormModal = false;

        unset($this->classOptions, $this->copyOptions);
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
     * Resolve an academic year of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    private function findSchoolYearOrFail(mixed $academicYearId): AcademicYear
    {
        $trimmedId = is_string($academicYearId) ? trim($academicYearId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail();
    }

    /**
     * Resolve an exam of the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<Exam>
     */
    private function findSchoolExamOrFail(mixed $examId): Exam
    {
        $trimmedId = is_string($examId) ? trim($examId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Exam::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail();
    }
}
