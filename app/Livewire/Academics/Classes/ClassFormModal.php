<?php

namespace App\Livewire\Academics\Classes;

use App\Actions\Classes\CreateSchoolClass;
use App\Actions\Classes\UpdateSchoolClass;
use App\Enums\SchoolClassStatus;
use App\Livewire\Forms\SchoolClassForm;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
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
 * Create and edit modal for school classes, embedded by the Classes tab.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal,
 * never the classes table. The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads
 * its data on CLASSES_CHANGED_EVENT.
 *
 * @property-read bool $canCreate
 * @property-read list<SchoolClassStatus> $statusOptions
 */
class ClassFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a class.
     */
    public const string OPEN_CREATE_EVENT = 'open-class-create';

    /**
     * Browser event that opens the modal to edit a class, with a `classId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-class-edit';

    /**
     * Browser event dispatched when class data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string CLASSES_CHANGED_EVENT = 'classes-changed';

    /** Server-locked ULID of the class being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Whether renaming is disabled because linked school records already reference this class. */
    #[Locked]
    public bool $isNameLocked = false;

    /** Server-locked original class name used for warning copy and lock recovery. */
    #[Locked]
    public ?string $editingOriginalName = null;

    /** Whether the edited class was active when the modal opened. */
    #[Locked]
    public bool $editingWasActive = false;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public SchoolClassForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize class access on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', SchoolClass::class);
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
     * Open the modal to add a class.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(): void
    {
        abort_unless($this->canCreate, 403);

        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a class in the current school, checking manageAny (403) before the ID (404).
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $classId): void
    {
        $this->authorize('manageAny', SchoolClass::class);

        $schoolClass = $this->findSchoolClassOrFail($classId);

        $this->authorize('update', $schoolClass);

        $this->resetForm();

        $this->editingId = $schoolClass->id;
        $this->isNameLocked = $schoolClass->hasLinkedData();
        $this->editingOriginalName = $schoolClass->name;
        $this->editingWasActive = $schoolClass->isActive();
        $this->editingVersion = $schoolClass->versionToken();
        $this->form->fillFromClass($schoolClass);
        $this->showFormModal = true;
    }

    /**
     * Create or update a class through the hardened action layer.
     */
    public function save(CreateSchoolClass $createSchoolClass, UpdateSchoolClass $updateSchoolClass): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->createNewClass($actor, $createSchoolClass)
            : $this->updateExistingClass($actor, $updateSchoolClass);

        if ($saved) {
            $this->resetForm();
            $this->dispatch(self::CLASSES_CHANGED_EVENT);
        }
    }

    /**
     * Determine whether the authenticated user may add classes.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', SchoolClass::class) ?? false;
    }

    /**
     * Get the status choices for the current modal mode (new classes are always active).
     *
     * @return list<SchoolClassStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return $this->editingId === null ? [SchoolClassStatus::Active] : SchoolClassStatus::cases();
    }

    /**
     * Render the class create/edit modal.
     */
    public function render(): View
    {
        return view('livewire.academics.classes.class-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset(['editingId', 'isNameLocked', 'editingOriginalName', 'editingWasActive', 'editingVersion']);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;

        unset($this->statusOptions);
    }

    /**
     * Persist a new active class inside the current school.
     */
    private function createNewClass(User $actor, CreateSchoolClass $createSchoolClass): bool
    {
        abort_unless($this->canCreate, 403);

        try {
            $createSchoolClass->handle($actor, $this->form->payload(forcedStatus: SchoolClassStatus::Active));
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add classes.'));

            return false;
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Class created.'));

        return true;
    }

    /**
     * Persist edits or a status change for the locked class target.
     */
    private function updateExistingClass(User $actor, UpdateSchoolClass $updateSchoolClass): bool
    {
        try {
            $schoolClass = $this->findSchoolClassOrFail($this->editingId);
            $wasActive = $schoolClass->isActive();

            $updatedClass = $updateSchoolClass->handle($actor, $schoolClass, $this->form->payload($this->editingVersion));
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this class.'));

            return false;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This class is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            $this->applyUpdateValidationException($exception);

            return false;
        }

        if ($wasActive && $updatedClass->isInactive()) {
            Flux::toast(variant: 'success', text: __('Class marked inactive.'));
        } elseif (! $wasActive && $updatedClass->isActive()) {
            Flux::toast(variant: 'success', text: __('Class marked active.'));
        } elseif ($updatedClass->versionToken() === $this->editingVersion) {
            Flux::toast(text: __('No changes to save.'));
        } else {
            Flux::toast(variant: 'success', text: __('Class updated.'));
        }

        return true;
    }

    /**
     * Show update validation errors, locking the name field when the server reports linked records.
     */
    private function applyUpdateValidationException(ValidationException $exception): void
    {
        $errors = $exception->errors();

        // A record-level error means the class changed elsewhere, so the tab re-reads it too.
        if (array_key_exists('school_class', $errors)) {
            $this->dispatch(self::CLASSES_CHANGED_EVENT);
        } elseif (! $this->isNameLocked && in_array(__(UpdateSchoolClass::LINKED_NAME_LOCKED_MESSAGE), $errors['name'] ?? [], true)) {
            $this->isNameLocked = true;

            if ($this->editingOriginalName !== null) {
                $this->form->name = $this->editingOriginalName;
            }
        }

        $this->form->applyValidationException($exception);
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::CLASSES_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a class from the current school or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<SchoolClass>
     */
    private function findSchoolClassOrFail(mixed $classId): SchoolClass
    {
        $trimmedId = is_string($classId) ? trim($classId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return SchoolClass::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail();
    }
}
