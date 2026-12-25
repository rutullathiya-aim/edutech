<?php

namespace App\Livewire\Students\Fees;

use App\Actions\Fees\AssignEnrollmentConcession;
use App\Livewire\Students\Fees\Concerns\InteractsWithStudentFeeEnrollment;
use App\Models\ConcessionType;
use App\Models\EnrollmentConcession;
use App\Models\Scopes\SchoolScope;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Modal that assigns a concession type to one enrollment from the student Fees tab.
 *
 * @property-read Collection<int, ConcessionType> $availableConcessionTypes
 */
class AssignConcessionModal extends Component
{
    use InteractsWithStudentFeeEnrollment;

    /**
     * Browser event that opens the modal, with an `enrollmentId` parameter.
     */
    public const string OPEN_EVENT = 'open-student-concession-assign';

    /** Concession type ULID. Not locked because it is bound with wire:model. */
    public mixed $concessionTypeId = '';

    /** Approval reason. Not locked because it is bound with wire:model. */
    public mixed $reason = '';

    /**
     * Re-authorize concession management on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('create', EnrollmentConcession::class);
    }

    /**
     * Open the modal for an enrollment of the host's student.
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $enrollmentId): void
    {
        $enrollment = $this->findStudentEnrollmentOrFail($enrollmentId);

        if ($enrollment->academicYear->isClosed()) {
            $this->closeAfterConflict(__('This academic year is closed. Concessions can no longer be changed.'));

            return;
        }

        $this->resetModal();
        $this->enrollmentId = $enrollment->id;
        $this->showModal = true;
    }

    /**
     * Assign the chosen concession type to the enrollment.
     */
    public function save(AssignEnrollmentConcession $assignEnrollmentConcession): void
    {
        $actor = $this->actor();

        if ($this->enrollmentId === null) {
            $this->resetModal();

            return;
        }

        $concessionType = $this->availableConcessionTypes->firstWhere('id', is_string($this->concessionTypeId) ? $this->concessionTypeId : null);

        if (! $concessionType instanceof ConcessionType) {
            $this->resetValidation();
            $this->addError('concessionTypeId', __('Select a concession type.'));

            return;
        }

        try {
            $assignEnrollmentConcession->handle(
                actor: $actor,
                enrollment: $this->findStudentEnrollmentOrFail($this->enrollmentId),
                concessionType: $concessionType,
                reason: is_string($this->reason) ? $this->reason : '',
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change this student\'s concessions.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This enrollment no longer exists. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $yearMessage = $exception->errors()['academic_year_id'][0] ?? null;

            if (is_string($yearMessage)) {
                $this->closeAfterConflict($yearMessage);

                return;
            }

            unset($this->availableConcessionTypes);
            $this->applyMappedErrors($exception->errors(), ['concession_type_id' => 'concessionTypeId'], 'reason');

            return;
        }

        $this->finishWithSuccess(__('Concession assigned. Reapply concessions to update unpaid charges.'));
    }

    /**
     * Load active concession types not yet assigned to the enrollment.
     *
     * @return Collection<int, ConcessionType>
     */
    #[Computed]
    public function availableConcessionTypes(): Collection
    {
        if ($this->enrollmentId === null || ! Str::isUlid($this->enrollmentId)) {
            return new Collection;
        }

        $schoolId = CurrentSchool::idOrFail();

        return ConcessionType::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->active()
            ->whereNotIn('id', EnrollmentConcession::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('enrollment_id', $this->enrollmentId)
                ->select('concession_type_id'))
            ->orderBy('name')
            ->get(['id', 'school_id', 'name', 'kind', 'value']);
    }

    /**
     * Render the assign-concession modal.
     */
    public function render(): View
    {
        return view('livewire.students.fees.assign-concession-modal');
    }

    /**
     * Clear the target and inputs and close the modal.
     */
    protected function resetModal(): void
    {
        $this->reset(['enrollmentId', 'concessionTypeId', 'reason']);
        $this->resetValidation();
        $this->showModal = false;
        unset($this->availableConcessionTypes);
    }
}
