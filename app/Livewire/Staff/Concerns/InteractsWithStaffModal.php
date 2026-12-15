<?php

namespace App\Livewire\Staff\Concerns;

use App\Actions\Staff\CreateStaff;
use App\Actions\Staff\UpdateStaff;
use App\Enums\MembershipStatus;
use App\Livewire\Forms\StaffForm;
use App\Models\Membership;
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
 * Create, edit, and status-change modal lifecycle for school staff memberships.
 *
 * @property-read bool $canCreate
 * @property-read bool $canManage
 */
trait InteractsWithStaffModal
{
    /** Server-locked ULID of the membership being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked original staff member name used for warning copy. */
    #[Locked]
    public ?string $editingOriginalName = null;

    /** Whether the edited membership was active when the modal opened. */
    #[Locked]
    public bool $editingWasActive = false;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public StaffForm $form;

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
     * Open the modal to invite a new staff member.
     */
    public function openCreateModal(): void
    {
        $this->authorize('create', Membership::class);
        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a staff membership in the current school.
     * Disabled memberships can be edited to re-enable them.
     */
    public function openEditModal(mixed $membershipId): void
    {
        $membership = $this->findSchoolMembershipOrFail($membershipId);
        $this->authorize('update', $membership);
        $this->resetForm();

        $this->editingId = $membership->id;
        $this->editingOriginalName = $membership->user->name;
        $this->editingWasActive = $membership->isActive();
        $this->editingVersion = $membership->versionToken();
        $this->form->fillFromMembership($membership);
        $this->showFormModal = true;
    }

    /**
     * Create or update a staff membership through the hardened action layer.
     */
    public function save(CreateStaff $createStaff, UpdateStaff $updateStaff): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->createNewStaff($actor, $createStaff)
            : $this->updateExistingStaff($actor, $updateStaff);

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
        $this->reset(['editingId', 'editingOriginalName', 'editingWasActive', 'editingVersion']);
        $this->form->resetState();
        $this->resetValidation();
        $this->clearModalComputedCaches();
        $this->showFormModal = false;
    }

    /**
     * Get the lifecycle status options available in the current modal mode.
     * Cached per-request as a computed property and cleared mid-request by clearModalComputedCaches().
     *
     * @return list<MembershipStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return $this->editingId === null
            ? [MembershipStatus::Active]
            : MembershipStatus::cases();
    }

    /**
     * Determine whether saving with the selected status will disable an active staff member.
     */
    #[Computed]
    public function isDisablingSelected(): bool
    {
        return $this->editingId !== null
            && $this->editingWasActive
            && $this->form->status === MembershipStatus::Disabled->value;
    }

    /**
     * Persist a new staff invitation inside the current school.
     */
    private function createNewStaff(User $actor, CreateStaff $createStaff): bool
    {
        $this->authorize('create', Membership::class);

        try {
            $createStaff->handle(
                $actor,
                $this->form->payload(forcedStatus: MembershipStatus::Active),
            );
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Staff invitation sent.'));

        return true;
    }

    /**
     * Persist edits or status change for the locked membership target.
     */
    private function updateExistingStaff(User $actor, UpdateStaff $updateStaff): bool
    {
        try {
            $membership = $this->findSchoolMembershipOrFail($this->editingId);
            $this->authorize('update', $membership);
            $wasActive = $membership->isActive();

            $updatedMembership = $updateStaff->handle(
                $actor,
                $membership,
                $this->form->payload($this->editingVersion),
            );
        } catch (ModelNotFoundException) {
            $this->resetForm();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This staff member is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            if (array_key_exists('membership', $exception->errors())) {
                $this->clearComputedCaches();
                $this->form->applyValidationException($exception);

                return false;
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(
            variant: 'success',
            text: ! $updatedMembership->isActive()
                ? __('Staff member disabled.')
                : (! $wasActive
                    ? __('Staff member re-enabled.')
                    : __('Staff member updated.')),
        );

        return true;
    }

    /**
     * Clear modal-specific computed caches before re-rendering.
     */
    protected function clearModalComputedCaches(): void
    {
        unset(
            $this->statusOptions,
            $this->isDisablingSelected,
        );
    }

    /**
     * Resolve a membership from the current school or abort cleanly if tampered input is not a valid ULID.
     */
    private function findSchoolMembershipOrFail(mixed $membershipId): Membership
    {
        $trimmedId = is_string($membershipId) ? trim($membershipId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Membership::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->with(['user:id,name,email', 'user.roles'])
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail();
    }

    /**
     * Clear all component computed property caches.
     */
    abstract protected function clearComputedCaches(): void;
}
