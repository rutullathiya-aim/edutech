<?php

namespace App\Livewire\Students\Fees\Concerns;

use App\Livewire\Students\Show\Fees;
use App\Models\Enrollment;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

/**
 * Shared state and lookups for the student Fees tab modals, which act on one enrollment of one student.
 *
 * The host passes the student ULID at mount, so a tampered open event cannot reach another student's enrollment.
 */
trait InteractsWithStudentFeeEnrollment
{
    /** Server-locked ULID of the student whose fee ledger hosts this modal. */
    #[Locked]
    public string $studentId = '';

    /** Server-locked ULID of the enrollment the modal acts on. */
    #[Locked]
    public ?string $enrollmentId = null;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showModal = false;

    /**
     * Scope the modal to the host's student.
     */
    public function mount(string $studentId): void
    {
        $this->studentId = $studentId;
    }

    /**
     * Clear the modal when it closes, or block a tampered client open that has no target enrollment.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->enrollmentId === null) {
            $this->resetModal();
        }
    }

    /**
     * Clear the modal's target, inputs and validation state, and close it.
     */
    abstract protected function resetModal(): void;

    /**
     * Resolve the signed-in user or abort.
     */
    protected function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Resolve an enrollment of the host's student in the current school, with the relations the fee actions read.
     *
     * @throws ModelNotFoundException<Enrollment>
     */
    protected function findStudentEnrollmentOrFail(mixed $enrollmentId): Enrollment
    {
        if (! is_string($enrollmentId) || ! Str::isUlid($enrollmentId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }

        $schoolId = CurrentSchool::idOrFail();

        return Enrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->where('student_id', $this->studentId)
            ->with([
                'academicYear:id,school_id,name,starts_on,ends_on,is_current,closed_at',
                'section:id,school_id,class_id,academic_year_id,name',
            ])
            ->findOrFail($enrollmentId);
    }

    /**
     * Close the modal, refresh the host ledger, and explain why the change could not be saved.
     */
    protected function closeAfterConflict(string $message): void
    {
        $this->resetModal();
        $this->dispatch(Fees::LEDGER_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Close the modal, refresh the host ledger, and confirm the change.
     */
    protected function finishWithSuccess(string $message): void
    {
        $this->resetModal();
        $this->dispatch(Fees::LEDGER_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: $message);
    }

    /**
     * Show action validation errors beside the modal fields, mapping action keys to property names.
     *
     * @param  array<string, array<int, string>>  $errors
     * @param  array<string, string>  $fieldMap
     */
    protected function applyMappedErrors(array $errors, array $fieldMap, string $fallbackField): void
    {
        $this->resetValidation();

        foreach ($errors as $key => $messages) {
            foreach ($messages as $message) {
                $this->addError($fieldMap[$key] ?? $fallbackField, $message);
            }
        }
    }
}
