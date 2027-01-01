<?php

namespace App\Livewire\Students;

use App\Actions\Students\UpdateGuardian;
use App\Models\Guardian;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Edit modal for a linked guardian's school directory details, embedded by the student edit page and the Guardians tab.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal, never the host
 * page. Hosts open it with the OPEN_EDIT_EVENT browser event and re-read their data on GUARDIAN_CHANGED_EVENT.
 */
class GuardianFormModal extends Component
{
    /**
     * Browser event that opens the modal, with `studentId` and `guardianId` parameters.
     */
    public const string OPEN_EDIT_EVENT = 'open-guardian-edit';

    /**
     * Browser event dispatched when guardian links or details changed, or a save found them changed elsewhere, so hosts re-read them.
     */
    public const string GUARDIAN_CHANGED_EVENT = 'guardian-changed';

    /** Server-locked ULID of the student whose guardian is being edited. */
    #[Locked]
    public ?string $studentId = null;

    /** Server-locked ULID of the guardian being edited. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Whether the guardian has a connected parent portal account. */
    #[Locked]
    public bool $editingHasPortalAccount = false;

    /** Whether the guardian is the primary contact for any student, which makes a mobile number required. */
    #[Locked]
    public bool $editingIsPrimary = false;

    /** Guardian name. Not locked because bound with wire:model. */
    public mixed $name = '';

    /** Guardian mobile number. Not locked because bound with wire:model. */
    public mixed $mobile = '';

    /** Guardian email address. Not locked because bound with wire:model. */
    public mixed $email = '';

    /** Guardian occupation. Not locked because bound with wire:model. */
    public mixed $occupation = '';

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize student directory access on every Livewire request, like the host pages.
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Student::class);
    }

    /**
     * Clear the form when the modal closes, or block a tampered client open that has no authorized target.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || $this->editingId === null) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to edit a guardian linked to the given student in the current school.
     *
     * Checks StudentsManage (403) before resolving the IDs (404) so unauthorized actors cannot probe IDs.
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $studentId, mixed $guardianId): void
    {
        $this->authorize('manageAny', Student::class);

        $student = $this->findSchoolStudentOrFail($studentId);
        $this->authorize('update', $student);

        $guardian = $this->findLinkedGuardianOrFail($student->id, $guardianId);
        $this->authorize('update', $guardian);

        $this->resetForm();

        $this->studentId = $student->id;
        $this->editingId = $guardian->id;
        $this->editingVersion = $guardian->versionToken();
        $this->editingHasPortalAccount = $guardian->user_id !== null;
        $this->editingIsPrimary = StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $guardian->school_id)
            ->where('guardian_id', $guardian->id)
            ->where('is_primary', true)
            ->exists();
        $this->name = $guardian->name;
        $this->mobile = $guardian->mobile ?? '';
        $this->email = $guardian->email ?? '';
        $this->occupation = $guardian->occupation ?? '';
        $this->showFormModal = true;
    }

    /**
     * Save directory edits for the locked guardian target through UpdateGuardian.
     */
    public function save(UpdateGuardian $updateGuardian): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || $this->studentId === null || $this->editingId === null) {
            abort(403);
        }

        $this->resetValidation();

        try {
            $guardian = $this->findLinkedGuardianOrFail($this->studentId, $this->editingId);

            $result = $updateGuardian->handle($actor, $guardian, [
                'name' => $this->name,
                'mobile' => $this->mobile,
                'email' => $this->email,
                'occupation' => $this->occupation,
                'expected_version' => $this->editingVersion,
            ]);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this guardian.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This guardian is no longer linked to the student.'));

            return;
        } catch (ValidationException $exception) {
            // A guardian-level error means the record changed elsewhere, so the host page re-reads it too.
            if (array_key_exists('guardian', $exception->errors())) {
                $this->dispatch(self::GUARDIAN_CHANGED_EVENT);
            }

            throw $exception;
        }

        $this->resetForm();

        if (! $result['changed']) {
            Flux::toast(text: __('No changes to save.'));

            return;
        }

        $this->dispatch(self::GUARDIAN_CHANGED_EVENT);

        if ($result['revoked_pending_invitation']) {
            Flux::toast(
                variant: 'warning',
                text: __('Guardian updated. Their pending portal invitation was revoked because contact details changed.'),
            );

            return;
        }

        Flux::toast(variant: 'success', text: __('Guardian updated.'));
    }

    /**
     * Render the guardian edit modal.
     */
    public function render(): View
    {
        return view('livewire.students.guardian-form-modal');
    }

    /**
     * Close the modal, ask hosts to re-read their data, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::GUARDIAN_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset([
            'studentId',
            'editingId',
            'editingVersion',
            'editingHasPortalAccount',
            'editingIsPrimary',
            'name',
            'mobile',
            'email',
            'occupation',
        ]);
        $this->resetValidation();
        $this->showFormModal = false;
    }

    /**
     * Resolve a student from the current school or abort cleanly if the ID is tampered.
     */
    private function findSchoolStudentOrFail(mixed $studentId): Student
    {
        $trimmedId = is_string($studentId) ? trim($studentId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail();
    }

    /**
     * Resolve a guardian linked to the student inside the current school, or fail with 404.
     *
     * @throws ModelNotFoundException<Guardian>
     */
    private function findLinkedGuardianOrFail(string $studentId, mixed $guardianId): Guardian
    {
        $trimmedId = is_string($guardianId) ? trim($guardianId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $schoolId = CurrentSchool::idOrFail();

        return Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereHas('studentGuardians', static function ($query) use ($schoolId, $studentId): void {
                $query->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', $schoolId)
                    ->where('student_id', $studentId);
            })
            ->findOrFail($trimmedId);
    }
}
