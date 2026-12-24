<?php

namespace App\Livewire\Academics\Concerns;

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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Create and edit modal lifecycle for school subjects.
 *
 * @property-read bool $canCreate
 * @property-read bool $canManage
 */
trait InteractsWithSubjectModal
{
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

    /** Whether the create/edit modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Clear edit state and validation errors when the modal closes, or block unauthorized client opens.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManage || ($this->editingId === null && ! $this->canCreate)) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to create a new subject.
     */
    public function openCreateModal(): void
    {
        $this->authorize('create', Subject::class);
        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an existing subject in the current school.
     */
    public function openEditModal(mixed $subjectId): void
    {
        // Enforce class-level manage ability (403) before validating ID format or running scoped lookup (404).
        $this->authorize('create', Subject::class);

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

        if (! $saved) {
            return;
        }

        $this->resetForm();
        $this->clearComputedCaches();
    }

    /**
     * Cancel and reset the subject modal form state.
     */
    public function cancel(): void
    {
        $this->resetForm();
    }

    /**
     * Clear form inputs, editing target, and validation state.
     */
    public function resetForm(): void
    {
        $this->reset(['editingId', 'editingOriginalName', 'editingWasActive', 'editingVersion']);
        $this->form->resetState();
        $this->resetValidation();
        $this->clearModalComputedCaches();
        $this->showFormModal = false;
    }

    /**
     * Get all subject category enum options.
     *
     * @return list<SubjectKind>
     */
    #[Computed]
    public function subjectKinds(): array
    {
        return SubjectKind::cases();
    }

    /**
     * Get the lifecycle status options available in the current modal mode.
     *
     * @return list<SubjectStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return $this->editingId === null
            ? [SubjectStatus::Active]
            : SubjectStatus::cases();
    }

    /**
     * Determine whether saving with the selected status will mark an active subject inactive.
     */
    #[Computed]
    public function willInactivateSubject(): bool
    {
        return $this->editingId !== null
            && $this->editingWasActive
            && $this->form->status === SubjectStatus::Inactive->value;
    }

    /**
     * Persist a new active subject inside the current school.
     */
    private function createNewSubject(User $actor, CreateSubject $createSubject): bool
    {
        $this->authorize('create', Subject::class);

        try {
            $createSubject->handle(
                $actor,
                $this->form->payload(forcedStatus: SubjectStatus::Active),
            );
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Subject created.'));

        return true;
    }

    /**
     * Persist updates for the locked school subject target.
     */
    private function updateExistingSubject(User $actor, UpdateSubject $updateSubject): bool
    {
        $this->authorize('create', Subject::class);

        try {
            $subject = $this->findSchoolSubjectOrFail($this->editingId);
            $this->authorize('update', $subject);

            $wasActive = $subject->isActive();

            $updatedSubject = $updateSubject->handle(
                $actor,
                $subject,
                $this->form->payload($this->editingVersion),
            );
        } catch (ModelNotFoundException) {
            $this->resetForm();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This subject is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            if (array_key_exists('subject', $exception->errors())) {
                $this->clearComputedCaches();
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        if ($wasActive && $updatedSubject->isInactive()) {
            Flux::toast(variant: 'success', text: __('Subject marked inactive.'));
        } elseif (! $wasActive && $updatedSubject->isActive()) {
            Flux::toast(variant: 'success', text: __('Subject marked active.'));
        } else {
            Flux::toast(variant: 'success', text: __('Subject updated.'));
        }

        return true;
    }

    /**
     * Clear modal-specific computed caches before re-rendering.
     */
    protected function clearModalComputedCaches(): void
    {
        unset(
            $this->statusOptions,
            $this->willInactivateSubject,
        );
    }

    /**
     * Resolve a subject from the current school or abort cleanly if tampered input is not a valid ULID.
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

    /**
     * Clear all component computed property caches.
     */
    abstract protected function clearComputedCaches(): void;
}
