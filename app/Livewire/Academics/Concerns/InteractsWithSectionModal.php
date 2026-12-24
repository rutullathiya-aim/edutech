<?php

namespace App\Livewire\Academics\Concerns;

use App\Actions\Sections\CreateSection;
use App\Actions\Sections\DeleteSection;
use App\Actions\Sections\UpdateSection;
use App\Livewire\Forms\SectionForm;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Create, edit, and delete confirmation modal lifecycle for school sections.
 *
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read bool $canCreate
 * @property-read bool $canDelete
 * @property-read bool $canManage
 * @property-read bool $canAssignClassTeacher
 */
trait InteractsWithSectionModal
{
    /** Server-locked ULID of the section being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Whether class and section name are locked because enrollments or attendance sessions already exist. */
    #[Locked]
    public bool $isIdentityLocked = false;

    /** Server-locked original class ULID used to recover locked edits safely. */
    #[Locked]
    public ?string $editingOriginalClassId = null;

    /** Server-locked original class display name used when the class was later marked inactive. */
    #[Locked]
    public ?string $editingOriginalClassName = null;

    /** Server-locked original section name used to recover locked edits safely. */
    #[Locked]
    public ?string $editingOriginalName = null;

    /** Server-locked original class teacher ULID used to display disabled teachers safely on edit. */
    #[Locked]
    public ?string $editingOriginalClassTeacherId = null;

    /** Server-locked original class teacher display name used when the staff member was later disabled. */
    #[Locked]
    public ?string $editingOriginalClassTeacherName = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Server-locked ULID of the section targeted for deletion. */
    #[Locked]
    public ?string $deletingId = null;

    /** Server-locked display label for the delete confirmation modal. */
    #[Locked]
    public ?string $deletingLabel = null;

    /** Server-locked optimistic-concurrency token checked on delete. */
    #[Locked]
    public ?string $deletingVersion = null;

    public SectionForm $form;

    /** Whether the create/edit modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /** Whether the delete confirmation modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showDeleteModal = false;

    /**
     * Clear edit state and validation errors when the modal closes, or block unauthorized client opens.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if (
            $value !== true
            || ! $this->canManage
            || ($this->editingId === null && ! $this->canCreate)
            || $this->isSelectedYearClosed
        ) {
            $this->resetForm();
        }
    }

    /**
     * Clear delete confirmation state when the modal closes, or block unauthorized client opens.
     */
    public function updatedShowDeleteModal(mixed $value): void
    {
        if ($value !== true || ! $this->canDelete || $this->deletingId === null || $this->isSelectedYearClosed) {
            $this->resetDeleteModal();
        }
    }

    /**
     * Open the modal to create a new section in the selected open academic year.
     */
    public function openCreateModal(): void
    {
        $this->authorize('create', Section::class);

        $selectedYear = $this->selectedAcademicYear;

        if (! $selectedYear instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Create an academic year before adding sections.'));

            return;
        }

        if ($selectedYear->isClosed()) {
            Flux::toast(variant: 'danger', text: __('A closed academic year is read-only.'));

            return;
        }

        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an existing section in the current school.
     */
    public function openEditModal(mixed $sectionId): void
    {
        // Enforce class-level manage ability (403) before validating ID format or running scoped lookup (404).
        $this->authorize('create', Section::class);

        $section = $this->findSchoolSectionOrFail($sectionId);
        $this->authorize('update', $section);

        if ($section->academicYear->isClosed()) {
            $this->handleClosedYearConflict(__(UpdateSection::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();

        $this->editingId = $section->id;
        $this->isIdentityLocked = $section->hasLinkedData();
        $this->editingOriginalClassId = $section->class_id;
        $this->editingOriginalClassName = $section->schoolClass->name;
        $this->editingOriginalName = $section->name;
        $this->editingOriginalClassTeacherId = $section->class_teacher_user_id;
        $this->editingOriginalClassTeacherName = $section->classTeacher?->name;
        $this->editingVersion = $section->versionToken();
        $this->form->fillFromSection($section);
        $this->showFormModal = true;
    }

    /**
     * Create or update a section through the hardened action layer.
     */
    public function save(CreateSection $createSection, UpdateSection $updateSection): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->createNewSection($actor, $createSection)
            : $this->updateExistingSection($actor, $updateSection);

        if (! $saved) {
            return;
        }

        $this->resetForm();
        $this->clearComputedCaches();
    }

    /**
     * Open the confirmation modal before deleting a section in an open academic year.
     */
    public function confirmDelete(mixed $sectionId): void
    {
        // Enforce class-level delete ability (403) before validating ID format or running scoped lookup (404).
        $this->authorize('delete', Section::class);

        $section = $this->findSchoolSectionOrFail($sectionId);
        $this->authorize('delete', $section);

        if ($section->academicYear->isClosed()) {
            Flux::toast(variant: 'danger', text: __('Sections in a closed academic year cannot be deleted.'));

            return;
        }

        $this->deletingId = $section->id;
        $this->deletingLabel = "{$section->schoolClass->name} - {$section->name}";
        $this->deletingVersion = $section->versionToken();
        $this->showDeleteModal = true;
    }

    /**
     * Delete the section targeted by the confirmation modal in an open academic year.
     */
    public function delete(DeleteSection $deleteSection): void
    {
        $this->authorize('delete', Section::class);

        if ($this->deletingId === null) {
            $this->resetDeleteModal();

            return;
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $section = $this->findSchoolSectionOrFail($this->deletingId);
            $this->authorize('delete', $section);
            $deleteSection->handle($actor, $section, $this->deletingVersion);
        } catch (ModelNotFoundException) {
            $this->resetDeleteModal();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This section no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $this->resetDeleteModal();
            $this->clearComputedCaches();

            $message = collect($exception->errors())->flatten()->first();
            Flux::toast(variant: 'danger', text: is_string($message) ? $message : __('Unable to delete section.'));

            return;
        }

        $this->resetDeleteModal();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Section deleted.'));
    }

    /**
     * Cancel and reset the section form modal state.
     */
    public function cancel(): void
    {
        $this->resetForm();
    }

    /**
     * Cancel and reset the delete confirmation modal state.
     */
    public function cancelDelete(): void
    {
        $this->resetDeleteModal();
    }

    /**
     * Clear form inputs, editing target, and validation state.
     */
    public function resetForm(): void
    {
        $this->reset([
            'editingId',
            'isIdentityLocked',
            'editingOriginalClassId',
            'editingOriginalClassName',
            'editingOriginalName',
            'editingOriginalClassTeacherId',
            'editingOriginalClassTeacherName',
            'editingVersion',
        ]);
        $this->form->resetState();
        $this->resetValidation();
        $this->showFormModal = false;
    }

    /**
     * Clear pending delete confirmation state.
     */
    public function resetDeleteModal(): void
    {
        $this->reset(['deletingId', 'deletingLabel', 'deletingVersion']);
        $this->showDeleteModal = false;
    }

    /**
     * Persist a new section in the selected academic year.
     */
    private function createNewSection(User $actor, CreateSection $createSection): bool
    {
        $this->authorize('create', Section::class);

        try {
            $academicYearId = is_string($this->academic_year_id) ? $this->academic_year_id : '';
            $createSection->handle(
                $actor,
                $this->form->payload(
                    $academicYearId,
                    includeClassTeacher: $this->canAssignClassTeacher,
                ),
            );
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Section created.'));

        return true;
    }

    /**
     * Persist edits to the locked section target while preserving concurrency and linked-data rules.
     */
    private function updateExistingSection(User $actor, UpdateSection $updateSection): bool
    {
        $this->authorize('create', Section::class);

        $section = null;

        try {
            $section = $this->findSchoolSectionOrFail($this->editingId);
            $this->authorize('update', $section);

            $updateSection->handle(
                $actor,
                $section,
                $this->form->payload(
                    $section->academic_year_id,
                    $this->editingVersion,
                    includeClassTeacher: $this->canAssignClassTeacher,
                ),
            );
        } catch (ModelNotFoundException) {
            $this->resetForm();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This section no longer exists.'));

            return false;
        } catch (ValidationException $exception) {
            if (in_array(__(UpdateSection::CLOSED_YEAR_MESSAGE), $exception->errors()['academic_year_id'] ?? [], true)) {
                $this->handleClosedYearConflict(__(UpdateSection::CLOSED_YEAR_MESSAGE));

                return false;
            }

            if (array_key_exists('section', $exception->errors())) {
                $this->clearComputedCaches();
                $this->form->applyValidationException($exception);

                return false;
            }

            $lockedMessage = __(UpdateSection::LINKED_IDENTITY_LOCKED_MESSAGE);
            $hitIdentityLock = in_array($lockedMessage, $exception->errors()['class_id'] ?? [], true)
                || in_array($lockedMessage, $exception->errors()['name'] ?? [], true);

            if (! $this->isIdentityLocked && $hitIdentityLock) {
                $this->isIdentityLocked = true;

                if ($this->editingOriginalClassId !== null) {
                    $this->form->class_id = $this->editingOriginalClassId;
                }

                if ($this->editingOriginalName !== null) {
                    $this->form->name = $this->editingOriginalName;
                }
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Section updated.'));

        return true;
    }

    /**
     * Close the modal and refresh table state when a section's academic year is already closed.
     */
    private function handleClosedYearConflict(string $message): void
    {
        $this->resetForm();
        $this->clearComputedCaches();
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a section belonging to the current school or abort cleanly if tampered input is not a valid ULID.
     *
     * @throws ModelNotFoundException<Section>
     */
    private function findSchoolSectionOrFail(mixed $sectionId): Section
    {
        $trimmedId = is_string($sectionId) ? trim($sectionId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->with([
                'academicYear:id,school_id,name,closed_at',
                'schoolClass:id,school_id,name',
                'classTeacher:id,name',
            ])
            ->firstOrFail();
    }

    /**
     * Clear all component computed property caches.
     */
    abstract protected function clearComputedCaches(): void;
}
