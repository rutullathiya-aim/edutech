<?php

namespace App\Livewire\Academics\Subjects;

use App\Actions\Subjects\CreateSubject;
use App\Actions\Subjects\UpdateSubject;
use App\Enums\SubjectKind;
use App\Enums\SubjectStatus;
use App\Livewire\Forms\SubjectForm;
use App\Models\Scopes\SchoolScope;
use App\Models\Subject;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Create and edit modal for school subjects, embedded by the Subjects tab.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal,
 * never the subjects table. The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads
 * its data on SUBJECTS_CHANGED_EVENT.
 *
 * @property-read bool $canCreate
 * @property-read list<SubjectKind> $subjectKinds
 * @property-read list<SubjectStatus> $statusOptions
 */
class SubjectFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a subject.
     */
    public const string OPEN_CREATE_EVENT = 'open-subject-create';

    /**
     * Browser event that opens the modal to edit a subject, with a `subjectId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-subject-edit';

    /**
     * Browser event dispatched when subject data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string SUBJECTS_CHANGED_EVENT = 'subjects-changed';

    /** Server-locked ULID of the subject being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked original subject name used for warning copy. */
    #[Locked]
    public ?string $editingOriginalName = null;

    /** Whether the edited subject was active when the modal opened. */
    #[Locked]
    public bool $editingWasActive = false;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public SubjectForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize subject access on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Subject::class);
    }

    /**
     * Clear the form when the modal closes, or block a tampered client open that has no authorized target.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || ($this->editingId === null && ! $this->canCreate)) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add a subject.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(): void
    {
        abort_unless($this->canCreate, 403);

        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a subject in the current school, checking manageAny (403) before the ID (404).
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $subjectId): void
    {
        $this->authorize('manageAny', Subject::class);

        $subject = $this->findSchoolSubjectOrFail($subjectId);

        $this->authorize('update', $subject);

        $this->resetForm();

        $this->editingId = $subject->id;
        $this->editingOriginalName = $subject->name;
        $this->editingWasActive = $subject->isActive();
        $this->editingVersion = $subject->versionToken();
        $this->form->fillFromSubject($subject);
        $this->showFormModal = true;
    }

    /**
     * Create or update a subject through the hardened action layer.
     */
    public function save(CreateSubject $createSubject, UpdateSubject $updateSubject): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->createNewSubject($actor, $createSubject)
            : $this->updateExistingSubject($actor, $updateSubject);

        if ($saved) {
            $this->resetForm();
            $this->dispatch(self::SUBJECTS_CHANGED_EVENT);
        }
    }

    /**
     * Determine whether the authenticated user may add subjects.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Subject::class) ?? false;
    }

    /**
     * Get all subject category options.
     *
     * @return list<SubjectKind>
     */
    #[Computed]
    public function subjectKinds(): array
    {
        return SubjectKind::cases();
    }

    /**
     * Get the status choices for the current modal mode (new subjects are always active).
     *
     * @return list<SubjectStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return $this->editingId === null ? [SubjectStatus::Active] : SubjectStatus::cases();
    }

    /**
     * Render the subject create/edit modal.
     */
    public function render(): View
    {
        return view('livewire.academics.subjects.subject-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset(['editingId', 'editingOriginalName', 'editingWasActive', 'editingVersion']);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;

        unset($this->statusOptions);
    }

    /**
     * Persist a new active subject inside the current school.
     */
    private function createNewSubject(User $actor, CreateSubject $createSubject): bool
    {
        abort_unless($this->canCreate, 403);

        try {
            $createSubject->handle($actor, $this->form->payload(forcedStatus: SubjectStatus::Active));
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add subjects.'));

            return false;
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Subject created.'));

        return true;
    }

    /**
     * Persist updates for the locked subject target.
     */
    private function updateExistingSubject(User $actor, UpdateSubject $updateSubject): bool
    {
        try {
            $subject = $this->findSchoolSubjectOrFail($this->editingId);
            $wasActive = $subject->isActive();

            $updatedSubject = $updateSubject->handle($actor, $subject, $this->form->payload($this->editingVersion));
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this subject.'));

            return false;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This subject is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            // A record-level error means the subject changed elsewhere, so the tab re-reads it too.
            if (array_key_exists('subject', $exception->errors())) {
                $this->dispatch(self::SUBJECTS_CHANGED_EVENT);
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        if ($wasActive && $updatedSubject->isInactive()) {
            Flux::toast(variant: 'success', text: __('Subject marked inactive.'));
        } elseif (! $wasActive && $updatedSubject->isActive()) {
            Flux::toast(variant: 'success', text: __('Subject marked active.'));
        } elseif ($updatedSubject->versionToken() === $this->editingVersion) {
            Flux::toast(text: __('No changes to save.'));
        } else {
            Flux::toast(variant: 'success', text: __('Subject updated.'));
        }

        return true;
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::SUBJECTS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a subject from the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<Subject>
     */
    private function findSchoolSubjectOrFail(mixed $subjectId): Subject
    {
        $trimmedId = is_string($subjectId) ? trim($subjectId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Subject::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail();
    }
}
