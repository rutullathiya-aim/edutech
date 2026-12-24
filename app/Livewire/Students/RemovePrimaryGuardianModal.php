<?php

namespace App\Livewire\Students;

use App\Actions\Students\DetachGuardian;
use App\Livewire\Students\Concerns\DescribesGuardianDetachWarnings;
use App\Models\Guardian;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Confirmation modal that picks a replacement primary contact before removing a student's primary guardian.
 *
 * Runs as its own component so opening the modal and failed validation render only the modal. Hosts open it with the
 * OPEN_EVENT browser event and re-read their data on GuardianFormModal::GUARDIAN_CHANGED_EVENT.
 *
 * @property-read Collection<int, StudentGuardian> $links
 */
class RemovePrimaryGuardianModal extends Component
{
    use DescribesGuardianDetachWarnings;

    /**
     * Browser event that opens the modal, with `studentId` and `guardianId` parameters.
     */
    public const string OPEN_EVENT = 'open-guardian-remove-primary';

    /** Server-locked ULID of the student losing the guardian link. */
    #[Locked]
    public ?string $studentId = null;

    /** Server-locked ULID of the primary guardian staged for removal. */
    #[Locked]
    public ?string $removingId = null;

    /** Replacement primary guardian ULID. Not locked because bound with wire:model. */
    public mixed $replacementPrimaryGuardianId = '';

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showModal = false;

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
     * Clear the modal when it closes, or block a tampered client open that has no authorized target.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->removingId === null) {
            $this->resetModal();
        }
    }

    /**
     * Open the modal for a guardian linked to the given student in the current school.
     *
     * Checks StudentsManage (403) before resolving the IDs (404) so unauthorized actors cannot probe IDs.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $studentId, mixed $guardianId): void
    {
        $this->authorize('manageAny', Student::class);

        $student = $this->findSchoolStudentOrFail($studentId);
        $this->authorize('update', $student);

        $trimmedGuardianId = is_string($guardianId) ? trim($guardianId) : '';

        if (! Str::isUlid($trimmedGuardianId)) {
            abort(404);
        }

        $this->resetModal();
        $this->studentId = $student->id;

        if (! $this->links->contains('guardian_id', $trimmedGuardianId)) {
            $this->resetModal();
            abort(404);
        }

        $this->removingId = $trimmedGuardianId;
        $firstEligibleReplacement = $this->links
            ->first(static fn (StudentGuardian $link): bool => $link->guardian_id !== $trimmedGuardianId && $link->guardian->mobile !== null);

        $this->replacementPrimaryGuardianId = $firstEligibleReplacement !== null ? $firstEligibleReplacement->guardian_id : '';
        $this->showModal = true;
    }

    /**
     * Replace the primary contact and detach the previous primary guardian atomically.
     */
    public function confirm(DetachGuardian $detachGuardian): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || $this->studentId === null || $this->removingId === null) {
            abort(403);
        }

        $this->resetValidation();

        try {
            $student = $this->findSchoolStudentOrFail($this->studentId);
            $guardian = $this->findSchoolGuardianOrFail($this->removingId);
            $replacementId = is_string($this->replacementPrimaryGuardianId) ? trim($this->replacementPrimaryGuardianId) : '';
            $replacement = $replacementId !== '' ? $this->findSchoolGuardianOrFail($replacementId) : null;

            $detachGuardian->handle($actor, $student, $guardian, $replacement);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change this student\'s guardians.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This guardian or student changed in another session. The page has been refreshed.'));

            return;
        }

        $this->resetModal();
        $this->dispatch(GuardianFormModal::GUARDIAN_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: __('Primary guardian replaced and previous link removed.'));
    }

    /**
     * Load the student's guardian links with the aggregates the detach warning reads.
     *
     * @return Collection<int, StudentGuardian>
     */
    #[Computed]
    public function links(): Collection
    {
        if ($this->studentId === null) {
            return new Collection;
        }

        $schoolId = CurrentSchool::idOrFail();

        return StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('student_id', $this->studentId)
            ->orderByDesc('is_primary')
            ->with([
                'guardian' => static function ($guardianQuery) use ($schoolId): void {
                    $guardianQuery->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->select(['id', 'school_id', 'user_id', 'name', 'mobile'])
                        ->withCount([
                            'studentGuardians as school_students_count' => static fn ($countQuery) => $countQuery
                                ->withoutGlobalScope(SchoolScope::class)
                                ->where('school_id', $schoolId),
                            'invitations as open_invitations_count' => static fn ($countQuery) => $countQuery
                                ->withoutGlobalScope(SchoolScope::class)
                                ->where('school_id', $schoolId)
                                ->open(),
                        ]);
                },
            ])
            ->get();
    }

    /**
     * Render the remove-primary-guardian modal.
     */
    public function render(): View
    {
        $removingLink = $this->removingId !== null
            ? $this->links->firstWhere('guardian_id', $this->removingId)
            : null;

        return view('livewire.students.remove-primary-guardian-modal', [
            'removalWarning' => $removingLink !== null ? $this->guardianDetachWarning($removingLink->guardian) : null,
        ]);
    }

    /**
     * Close the modal, ask hosts to re-read their data, and explain why the removal could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetModal();
        $this->dispatch(GuardianFormModal::GUARDIAN_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Clear the staged removal and validation state, and close the modal.
     */
    private function resetModal(): void
    {
        $this->reset(['studentId', 'removingId', 'replacementPrimaryGuardianId']);
        $this->resetValidation();
        $this->showModal = false;
        unset($this->links);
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
     * Resolve a guardian from the current school or abort cleanly if the ID is tampered.
     */
    private function findSchoolGuardianOrFail(string $guardianId): Guardian
    {
        if (! Str::isUlid($guardianId)) {
            abort(404);
        }

        return Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($guardianId)
            ->firstOrFail();
    }
}
