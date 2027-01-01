<?php

namespace App\Livewire\Academics\AcademicYears;

use App\Actions\AcademicYears\ReopenAcademicYear;
use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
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
 * Modal in which the school Owner reopens a closed academic year, giving the reason that goes into the activity log.
 *
 * Runs as its own component so opening, cancelling and confirming render only the modal, never the
 * academic years table. The tab opens it with OPEN_EVENT; the tab and the Academics header re-read their
 * data on AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT.
 */
class ReopenAcademicYearModal extends Component
{
    /**
     * Browser event that opens the modal, with an `academicYearId` parameter.
     */
    public const string OPEN_EVENT = 'open-academic-year-reopen';

    /** Server-locked ULID of the year being reopened. */
    #[Locked]
    public ?string $academicYearId = null;

    /** Server-locked year name shown in the heading. */
    #[Locked]
    public ?string $academicYearName = null;

    /** Server-locked version token of the year as the Owner saw it. */
    #[Locked]
    public ?string $version = null;

    /** Why the year is reopened. Not locked because it is bound with wire:model. */
    public mixed $reason = '';

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showModal = false;

    /**
     * Re-authorize academic year access on every Livewire request, like the host tab.
     *
     * Reopening itself is checked when the modal opens and again by the reopen action, so an Owner who loses
     * the permission mid-session gets a toast instead of a 403 page.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AcademicYear::class);
    }

    /**
     * Clear the modal when it closes, or block a tampered client open that has no target year.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->academicYearId === null) {
            $this->resetModal();
        }
    }

    /**
     * Open the modal for a closed year of the current school, checking reopen (403) before the ID (404).
     */
    #[On(self::OPEN_EVENT)]
    public function openModal(mixed $academicYearId): void
    {
        $this->authorize('reopen', AcademicYear::class);

        $academicYear = $this->findSchoolAcademicYearOrFail($academicYearId);

        $this->authorize('reopen', $academicYear);

        if (! $academicYear->isClosed()) {
            $this->closeAfterConflict(__('This academic year is not closed.'));

            return;
        }

        $this->resetModal();
        $this->academicYearId = $academicYear->id;
        $this->academicYearName = $academicYear->name;
        $this->version = $academicYear->versionToken();
        $this->showModal = true;
    }

    /**
     * Reopen the year with the entered reason.
     */
    public function reopen(ReopenAcademicYear $reopenAcademicYear): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if ($this->academicYearId === null) {
            $this->resetModal();

            return;
        }

        $this->resetValidation();

        try {
            $reopenedYear = $reopenAcademicYear->handle(
                $actor,
                $this->findSchoolAcademicYearOrFail($this->academicYearId),
                is_string($this->reason) ? $this->reason : '',
                $this->version,
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to reopen academic years.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This academic year is no longer available.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $conflictMessage = $errors['academic_year'][0] ?? null;

            if (is_string($conflictMessage)) {
                $this->closeAfterConflict($conflictMessage);

                return;
            }

            foreach ($errors['reason'] ?? [] as $message) {
                $this->addError('reason', $message);
            }

            return;
        }

        $this->resetModal();
        $this->dispatch(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT);
        Flux::toast(variant: 'success', text: __('Academic year :name reopened.', ['name' => $reopenedYear->name]));
    }

    /**
     * Render the reopen modal.
     */
    public function render(): View
    {
        return view('livewire.academics.academic-years.reopen-academic-year-modal');
    }

    /**
     * Clear the target and reason and close the modal.
     */
    private function resetModal(): void
    {
        $this->reset(['academicYearId', 'academicYearName', 'version', 'reason']);
        $this->resetValidation();
        $this->showModal = false;
    }

    /**
     * Close the modal, refresh the tab, and explain why the year could not be reopened.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetModal();
        $this->dispatch(AcademicYearFormModal::ACADEMIC_YEARS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve an academic year of the current school, or fail for a tampered ID.
     *
     * @throws ModelNotFoundException<AcademicYear>
     */
    private function findSchoolAcademicYearOrFail(mixed $academicYearId): AcademicYear
    {
        $trimmedId = is_string($academicYearId) ? trim($academicYearId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail();
    }
}
