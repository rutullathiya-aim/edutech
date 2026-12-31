<?php

namespace App\Livewire\Academics\AcademicYears;

use App\Actions\AcademicYears\CreateAcademicYear;
use App\Actions\AcademicYears\GetAcademicYearCloseChecklist;
use App\Actions\AcademicYears\UpdateAcademicYear;
use App\Enums\AcademicYearStatus;
use App\Livewire\Forms\AcademicYearForm;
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
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Create, edit, and close modal for academic years, embedded by the Academic years tab.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal,
 * never the academic years table. Status warnings and the close confirmation switch client-side with
 * Alpine. The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT; the tab and the Academics header
 * re-read their data on ACADEMIC_YEARS_CHANGED_EVENT.
 *
 * @property-read bool $canCreate
 * @property-read list<AcademicYearStatus> $statusOptions
 * @property-read list<array{key: string, variant: string, heading: string, text: string}> $closeChecklist
 * @property-read string $schoolTodayDate
 */
class AcademicYearFormModal extends Component
{
    /**
     * Browser event that opens the modal to add an academic year.
     */
    public const string OPEN_CREATE_EVENT = 'open-academic-year-create';

    /**
     * Browser event that opens the modal to edit an academic year, with an `academicYearId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-academic-year-edit';

    /**
     * Browser event dispatched when academic year data changed, or a save found it changed elsewhere.
     */
    public const string ACADEMIC_YEARS_CHANGED_EVENT = 'academic-years-changed';

    /** Server-locked ULID of the academic year being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Whether renaming is disabled because linked school records already reference this year. */
    #[Locked]
    public bool $isNameLocked = false;

    /** Server-locked original year name, used for the close confirmation and to undo edits when closing. */
    #[Locked]
    public ?string $editingOriginalName = null;

    /** Server-locked original start date, used to undo unsaved edits when switching Status to Closed. */
    #[Locked]
    public ?string $editingOriginalStartsOn = null;

    /** Server-locked original end date, used to undo unsaved edits when switching Status to Closed. */
    #[Locked]
    public ?string $editingOriginalEndsOn = null;

    /** Whether the edited year was current when the modal opened. */
    #[Locked]
    public bool $editingWasCurrent = false;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public AcademicYearForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize academic year access on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', AcademicYear::class);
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
     * Open the modal to add an academic year.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(): void
    {
        abort_unless($this->canCreate, 403);

        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an open or current academic year, checking manageAny (403) before the ID (404).
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $academicYearId): void
    {
        $this->authorize('manageAny', AcademicYear::class);

        $academicYear = $this->findSchoolAcademicYearOrFail($academicYearId);

        $this->authorize('update', $academicYear);

        if ($academicYear->isClosed()) {
            $this->closeAfterConflict(__(UpdateAcademicYear::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();

        $this->editingId = $academicYear->id;
        $this->isNameLocked = $academicYear->hasLinkedData();
        $this->editingOriginalName = $academicYear->name;
        $this->editingOriginalStartsOn = $academicYear->starts_on->toDateString();
        $this->editingOriginalEndsOn = $academicYear->ends_on->toDateString();
        $this->editingWasCurrent = $academicYear->is_current;
        $this->editingVersion = $academicYear->versionToken();
        $this->form->fillFromYear($academicYear);
        $this->showFormModal = true;
    }

    /**
     * Create, update, or close an academic year through the hardened action layer.
     */
    public function save(CreateAcademicYear $createAcademicYear, UpdateAcademicYear $updateAcademicYear): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->createNewAcademicYear($actor, $createAcademicYear)
            : $this->updateExistingAcademicYear($actor, $updateAcademicYear);

        if ($saved) {
            $this->resetForm();
            $this->dispatch(self::ACADEMIC_YEARS_CHANGED_EVENT);
        }
    }

    /**
     * Determine whether the authenticated user may add academic years.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', AcademicYear::class) ?? false;
    }

    /**
     * Get the status choices for the current modal mode.
     *
     * @return list<AcademicYearStatus>
     */
    #[Computed]
    public function statusOptions(): array
    {
        $options = [AcademicYearStatus::Open];

        if ($this->canSelectCurrentStatus()) {
            $options[] = AcademicYearStatus::Current;
        }

        if ($this->editingId !== null) {
            $options[] = AcademicYearStatus::Closed;
        }

        return $options;
    }

    /**
     * List what to check before closing the year being edited, shown when Closed is chosen.
     *
     * @return list<array{key: string, variant: string, heading: string, text: string}>
     */
    #[Computed]
    public function closeChecklist(): array
    {
        if ($this->editingId === null) {
            return [];
        }

        $academicYear = AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->find($this->editingId);

        return $academicYear instanceof AcademicYear ? app(GetAcademicYearCloseChecklist::class)->handle($academicYear) : [];
    }

    /**
     * Get today's YYYY-MM-DD date in India Standard Time for the client-side ended-year warning.
     */
    #[Computed]
    public function schoolTodayDate(): string
    {
        return CurrentSchool::getOrFail()->today()->toDateString();
    }

    /**
     * Render the academic year create/edit/close modal.
     */
    public function render(): View
    {
        return view('livewire.academics.academic-years.academic-year-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset([
            'editingId',
            'isNameLocked',
            'editingOriginalName',
            'editingOriginalStartsOn',
            'editingOriginalEndsOn',
            'editingWasCurrent',
            'editingVersion',
        ]);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;

        unset($this->statusOptions, $this->closeChecklist);
    }

    /**
     * Persist a new academic year inside the current school.
     */
    private function createNewAcademicYear(User $actor, CreateAcademicYear $createAcademicYear): bool
    {
        abort_unless($this->canCreate, 403);

        try {
            $createAcademicYear->handle($actor, $this->form->payload());
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add academic years.'));

            return false;
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Academic year created.'));

        return true;
    }

    /**
     * Persist edits or the closing of the locked academic year target.
     */
    private function updateExistingAcademicYear(User $actor, UpdateAcademicYear $updateAcademicYear): bool
    {
        try {
            $academicYear = $this->findSchoolAcademicYearOrFail($this->editingId);

            // A year closed elsewhere is read-only, so skip the action's school lock entirely.
            if ($academicYear->isClosed()) {
                $this->closeAfterConflict(__(UpdateAcademicYear::CLOSED_YEAR_MESSAGE));

                return false;
            }

            $updatedYear = $updateAcademicYear->handle($actor, $academicYear, $this->form->payload($this->editingVersion));
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this academic year.'));

            return false;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This academic year is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            $this->applyUpdateValidationException($exception);

            return false;
        }

        if ($updatedYear->isClosed()) {
            Flux::toast(variant: 'success', text: __('Academic year closed.'));
        } elseif ($updatedYear->versionToken() === $this->editingVersion) {
            Flux::toast(text: __('No changes to save.'));
        } else {
            Flux::toast(variant: 'success', text: __('Academic year updated.'));
        }

        return true;
    }

    /**
     * Show update validation errors, closing the modal for a year closed elsewhere and locking the name
     * field when the server reports linked records.
     */
    private function applyUpdateValidationException(ValidationException $exception): void
    {
        $errors = $exception->errors();

        if (in_array(__(UpdateAcademicYear::CLOSED_YEAR_MESSAGE), $errors['academic_year'] ?? [], true)) {
            $this->closeAfterConflict(__(UpdateAcademicYear::CLOSED_YEAR_MESSAGE));

            return;
        }

        // A record-level error means the year changed elsewhere, so the tab re-reads it too.
        if (array_key_exists('academic_year', $errors)) {
            $this->dispatch(self::ACADEMIC_YEARS_CHANGED_EVENT);
        } elseif (! $this->isNameLocked && in_array(__(UpdateAcademicYear::LINKED_NAME_LOCKED_MESSAGE), $errors['name'] ?? [], true)) {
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
        $this->dispatch(self::ACADEMIC_YEARS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Determine whether the Current status may be offered in the modal.
     */
    private function canSelectCurrentStatus(): bool
    {
        if ($this->editingId !== null && $this->editingWasCurrent) {
            return true;
        }

        return auth()->user()?->can('makeCurrent', AcademicYear::class) ?? false;
    }

    /**
     * Resolve an academic year from the current school or abort cleanly for tampered input.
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
