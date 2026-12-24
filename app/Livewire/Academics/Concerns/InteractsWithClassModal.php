<?php

namespace App\Livewire\Academics\Concerns;

use App\Actions\Classes\CreateSchoolClass;
use App\Actions\Classes\UpdateSchoolClass;
use App\Enums\SchoolClassStatus;
use App\Livewire\Forms\SchoolClassForm;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Create and edit modal lifecycle for school classes.
 *
 * @property-read bool $canCreate
 * @property-read bool $canManage
 */
trait InteractsWithClassModal
{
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
     * Open the modal to create a new class.
     */
    public function openCreateModal(): void
    {
        $this->authorize('create', SchoolClass::class);
        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an existing class in the current school.
     */
    public function openEditModal(mixed $classId): void
    {
        // Enforce class-level manage ability (403) before validating ID format or running scoped lookup (404).
        $this->authorize('create', SchoolClass::class);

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
     * Create or update a school class through the hardened action layer.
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

        if (! $saved) {
            return;
        }

        $this->resetForm();
        $this->clearComputedCaches();
    }

    /**
     * Clear form inputs, editing target, and validation state.
     */
    public function resetForm(): void
    {
        $this->reset(['editingId', 'isNameLocked', 'editingOriginalName', 'editingWasActive', 'editingVersion']);
        $this->form->resetState();
        $this->resetValidation();
        $this->clearModalComputedCaches();
        $this->showFormModal = false;
    }

    /**
     * Get the lifecycle status options available in the current modal mode.
     * Cached per-request as a computed property and cleared mid-request by clearModalComputedCaches().
     *
     * @return list<SchoolClassStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return $this->editingId === null
            ? [SchoolClassStatus::Active]
            : SchoolClassStatus::cases();
    }

    /**
     * Determine whether saving with the selected status will mark an active class inactive.
     */
    #[Computed]
    public function willInactivateClass(): bool
    {
        return $this->editingId !== null
            && $this->editingWasActive
            && $this->form->status === SchoolClassStatus::Inactive->value;
    }

    /**
     * Persist a new active class inside the current school.
     */
    private function createNewClass(User $actor, CreateSchoolClass $createSchoolClass): bool
    {
        $this->authorize('create', SchoolClass::class);

        try {
            $createSchoolClass->handle(
                $actor,
                $this->form->payload(forcedStatus: SchoolClassStatus::Active),
            );
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Class created.'));

        return true;
    }

    /**
     * Persist updates for the locked school class target.
     */
    private function updateExistingClass(User $actor, UpdateSchoolClass $updateSchoolClass): bool
    {
        $this->authorize('create', SchoolClass::class);

        $schoolClass = null;

        try {
            $schoolClass = $this->findSchoolClassOrFail($this->editingId);
            $this->authorize('update', $schoolClass);

            $wasActive = $schoolClass->isActive();

            $updatedClass = $updateSchoolClass->handle(
                $actor,
                $schoolClass,
                $this->form->payload($this->editingVersion),
            );
        } catch (ModelNotFoundException) {
            $this->resetForm();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This class is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            if (array_key_exists('school_class', $exception->errors())) {
                $this->clearComputedCaches();
                $this->form->applyValidationException($exception);

                return false;
            }

            if (
                ! $this->isNameLocked
                && $schoolClass instanceof SchoolClass
                && in_array(__(UpdateSchoolClass::LINKED_NAME_LOCKED_MESSAGE), $exception->errors()['name'] ?? [], true)
            ) {
                $this->isNameLocked = true;

                if ($this->editingOriginalName !== null) {
                    $this->form->name = $this->editingOriginalName;
                }
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: $wasActive && $updatedClass->isInactive() ? __('Class marked inactive.') : __('Class updated.'));

        return true;
    }

    /**
     * Clear modal-specific computed caches before re-rendering.
     */
    protected function clearModalComputedCaches(): void
    {
        unset(
            $this->statusOptions,
            $this->willInactivateClass,
        );
    }

    /**
     * Resolve a class from the current school or abort cleanly if tampered input is not a valid ULID.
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

    /**
     * Clear all component computed property caches.
     */
    abstract protected function clearComputedCaches(): void;
}
