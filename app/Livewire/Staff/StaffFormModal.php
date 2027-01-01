<?php

namespace App\Livewire\Staff;

use App\Actions\Staff\InviteStaff;
use App\Actions\Staff\UpdateStaff;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Forms\StaffForm;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Queries\StaffDirectoryQuery;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Invite and edit modal for school staff, embedded by the staff directory and the staff detail page.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal,
 * never the host page. Hosts open it with the OPEN_INVITE_EVENT and OPEN_EDIT_EVENT browser events and
 * re-read their data on STAFF_CHANGED_EVENT.
 *
 * @property-read bool $canCreate
 * @property-read list<SchoolRole> $assignableRoles
 * @property-read list<MembershipStatus> $statusOptions
 * @property-read bool $isDisablingSelected
 * @property-read list<string> $assignedOpenSections
 */
class StaffFormModal extends Component
{
    /**
     * Browser event that opens the modal to invite a new staff member.
     */
    public const string OPEN_INVITE_EVENT = 'open-staff-invite';

    /**
     * Browser event that opens the modal to edit a staff membership, with a `membershipId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-staff-edit';

    /**
     * Browser event dispatched when staff data changed, or a save found it changed elsewhere, so hosts re-read it.
     */
    public const string STAFF_CHANGED_EVENT = 'staff-changed';

    /** Server-locked ULID of the membership being edited, or null when inviting. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked target user ULID for the open class-teacher warning lookup when disabling. */
    #[Locked]
    public ?string $editingUserId = null;

    /** Whether the edited membership was effectively active when the modal opened. */
    #[Locked]
    public bool $editingWasActive = false;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Whether the actor is editing their own record, which keeps role and status read-only. */
    #[Locked]
    public bool $editingSelf = false;

    public StaffForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize staff directory access on every Livewire request, like the host pages.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Membership::class);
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
     * Open the modal to invite a new staff member.
     */
    #[On(self::OPEN_INVITE_EVENT)]
    public function openCreateModal(): void
    {
        abort_unless($this->canCreate, 403);

        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a staff membership in the current school.
     *
     * Checks StaffManage (403) before resolving the ID (404) so unauthorized actors cannot probe IDs.
     * Disabled and split-brain memberships open too, so they can be re-enabled. The actor's own record opens
     * for its employment details only.
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $membershipId): void
    {
        $this->authorize('manageAny', Membership::class);

        $membership = $this->findSchoolMembershipOrFail($membershipId);

        $this->authorize('updateEmploymentDetails', $membership);

        $this->resetForm();

        $this->editingId = $membership->id;
        $this->editingUserId = $membership->user_id;
        $this->editingSelf = $membership->user_id === auth()->id();
        $this->editingWasActive = $membership->isEffectivelyActiveStaff();
        $this->editingVersion = $this->versionTokenFor($membership);
        $this->form->fillFromMembership($membership);
        $this->showFormModal = true;
    }

    /**
     * Invite a new staff member or update the edited one through the hardened action layer.
     */
    public function save(InviteStaff $inviteStaff, UpdateStaff $updateStaff): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->inviteNewStaff($actor, $inviteStaff)
            : $this->updateExistingStaff($actor, $updateStaff);

        if ($saved) {
            $this->resetForm();
            $this->dispatch(self::STAFF_CHANGED_EVENT);
        }
    }

    /**
     * Determine whether the authenticated user may invite new staff members.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Invitation::class) ?? false;
    }

    /**
     * Return the roles the current actor may invite or assign.
     *
     * @return list<SchoolRole>
     */
    #[Computed]
    public function assignableRoles(): array
    {
        $actor = auth()->user();
        $schoolId = CurrentSchool::id();

        if (! $actor instanceof User || $schoolId === null) {
            return [];
        }

        $actorStaffRole = $actor->staffRoleForSchool($schoolId);

        return $actorStaffRole !== null ? SchoolRole::assignableBy($actorStaffRole) : [];
    }

    /**
     * Get the lifecycle status options for the edit form (invitations always create active staff).
     *
     * @return list<MembershipStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        return MembershipStatus::cases();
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
     * List open academic-year section labels where the edited active member is assigned as class teacher.
     *
     * Loaded with the modal, not when Disabled is picked, so the warning and the confirm text appear
     * client-side without a request; disabling clears these assignments.
     *
     * @return list<string>
     */
    #[Computed]
    public function assignedOpenSections(): array
    {
        if (! $this->showFormModal || $this->editingId === null || ! $this->editingWasActive || $this->editingSelf || $this->editingUserId === null) {
            return [];
        }

        $schoolId = CurrentSchool::id();

        if ($schoolId === null) {
            return [];
        }

        $sections = Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->forClassTeacher($this->editingUserId)
            ->whereHas('academicYear', static function (Builder $query) use ($schoolId): void {
                $query->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId)
                    ->whereNull('closed_at');
            })
            ->with([
                'schoolClass' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->select(['id', 'name']);
                },
            ])
            ->orderBy('name')
            ->get(['id', 'class_id', 'name']);

        $labels = [];

        foreach ($sections as $section) {
            $labels[] = trim($section->schoolClass->name.' - '.$section->name);
        }

        sort($labels, SORT_NATURAL | SORT_FLAG_CASE);

        return $labels;
    }

    /**
     * Render the staff invite/edit modal.
     */
    public function render(): View
    {
        return view('livewire.staff.staff-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset(['editingId', 'editingUserId', 'editingWasActive', 'editingVersion', 'editingSelf']);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;

        unset($this->isDisablingSelected, $this->assignedOpenSections);
    }

    /**
     * Create a new staff invitation inside the current school.
     */
    private function inviteNewStaff(User $actor, InviteStaff $inviteStaff): bool
    {
        abort_unless($this->canCreate, 403);

        try {
            $inviteStaff->handle($actor, $this->form->createPayload());
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to invite staff.'));

            return false;
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Staff invitation sent.'));

        return true;
    }

    /**
     * Persist edits or a status change for the locked membership target.
     */
    private function updateExistingStaff(User $actor, UpdateStaff $updateStaff): bool
    {
        try {
            $membership = $this->findSchoolMembershipOrFail($this->editingId);
            $wasActive = $membership->isEffectivelyActiveStaff();

            $updatedMembership = $updateStaff->handle(
                $actor,
                $membership,
                $this->form->updatePayload($this->editingVersion ?? '', includeRoleAndStatus: ! $this->editingSelf),
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this staff member.'));

            return false;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This staff member is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            // A membership-level error means the record changed elsewhere, so the host page re-reads it too.
            if (array_key_exists('membership', $exception->errors())) {
                $this->dispatch(self::STAFF_CHANGED_EVENT);
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        if (! $updatedMembership->isEffectivelyActiveStaff()) {
            Flux::toast(variant: 'success', text: __('Staff member disabled.'));
        } elseif (! $wasActive) {
            Flux::toast(variant: 'success', text: __('Staff member re-enabled.'));
        } elseif ($this->versionTokenFor($updatedMembership) === $this->editingVersion) {
            Flux::toast(text: __('No changes to save.'));
        } else {
            Flux::toast(variant: 'success', text: __('Staff member updated.'));
        }

        return true;
    }

    /**
     * Compute the optimistic-concurrency token for a staff membership loaded with its staff profile.
     */
    private function versionTokenFor(Membership $membership): ?string
    {
        return $membership->staffProfile?->versionToken($membership->user, $membership);
    }

    /**
     * Close the modal, refresh the host page, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::STAFF_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a staff membership from the current school or abort cleanly if tampered or non-staff.
     *
     * @throws ModelNotFoundException<Membership>
     */
    private function findSchoolMembershipOrFail(mixed $membershipId): Membership
    {
        $trimmedId = is_string($membershipId) ? trim($membershipId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return app(StaffDirectoryQuery::class)->findStaffMembershipOrFail(
            schoolId: CurrentSchool::idOrFail(),
            membershipId: $trimmedId,
        );
    }
}
