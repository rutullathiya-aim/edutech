<?php

namespace App\Livewire\Academics\Concerns;

use App\Actions\AcademicYears\CreateAcademicYear;
use App\Actions\AcademicYears\UpdateAcademicYear;
use App\Enums\AcademicYearStatus;
use App\Livewire\Academics\AcademicYears;
use App\Livewire\Forms\AcademicYearForm;
use App\Models\AcademicYear;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Create, edit, and closing-confirmation modal lifecycle for school academic years.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read string $schoolTodayDate
 */
trait InteractsWithAcademicYearModal
{
    /** Server-locked ULID of the academic year being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Whether renaming is disabled because linked school records already reference this year. */
    #[Locked]
    public bool $isNameLocked = false;

    /** Server-locked original year name used for close confirmation and warning copy. */
    #[Locked]
    public ?string $editingOriginalName = null;

    /** Server-locked original start date used to restore unsaved edits if switching to Closed. */
    #[Locked]
    public ?string $editingOriginalStartsOn = null;

    /** Server-locked original end date used to restore unsaved edits if switching to Closed. */
    #[Locked]
    public ?string $editingOriginalEndsOn = null;

    /** Whether unsaved name or date edits were reset when switching Status to Closed. */
    #[Locked]
    public bool $discardedPendingEditsOnClose = false;

    /** Whether the edited year was current when the modal opened. */
    #[Locked]
    public bool $editingWasCurrent = false;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public AcademicYearForm $form;

    /** Whether the create/edit/close modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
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
     * Open the modal to create a new academic year.
     */
    public function openCreateModal(): void
    {
        $this->authorize('create', AcademicYear::class);
        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an open or current academic year in the current school.
     */
    public function openEditModal(mixed $academicYearId): void
    {
        // Enforce class-level manage ability (403) before validating ID format or running scoped lookup (404).
        $this->authorize('create', AcademicYear::class);

        $academicYear = $this->findSchoolAcademicYearOrFail($academicYearId);
        $this->authorize('update', $academicYear);

        if ($academicYear->isClosed()) {
            $this->handleClosedYearConflict();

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
     * Restore unsaved name or date edits when switching Status to Closed so readonly inputs stay valid.
     */
    public function updatedFormStatus(mixed $value): void
    {
        $this->discardedPendingEditsOnClose = false;

        if ($this->editingId === null || $value !== AcademicYearStatus::Closed->value) {
            return;
        }

        if (
            $this->editingOriginalName === null
            || $this->editingOriginalStartsOn === null
            || $this->editingOriginalEndsOn === null
        ) {
            return;
        }

        $hadPendingEdits = $this->form->name !== $this->editingOriginalName
            || $this->form->starts_on !== $this->editingOriginalStartsOn
            || $this->form->ends_on !== $this->editingOriginalEndsOn;

        if ($hadPendingEdits) {
            $this->form->name = $this->editingOriginalName;
            $this->form->starts_on = $this->editingOriginalStartsOn;
            $this->form->ends_on = $this->editingOriginalEndsOn;
            $this->form->resetValidation(['name', 'starts_on', 'ends_on']);
            $this->discardedPendingEditsOnClose = true;
        }
    }

    /**
     * Create or update an academic year through the hardened action layer.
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
        $this->reset([
            'editingId',
            'isNameLocked',
            'editingOriginalName',
            'editingOriginalStartsOn',
            'editingOriginalEndsOn',
            'discardedPendingEditsOnClose',
            'editingWasCurrent',
            'editingVersion',
        ]);
        $this->form->resetState();
        $this->resetValidation();
        $this->clearModalComputedCaches();
        $this->showFormModal = false;
    }

    /**
     * Get the status choices permitted in the current modal mode.
     * Cached per-request as a computed property; permissions are re-evaluated on every Livewire request
     * and cleared mid-request by clearModalComputedCaches().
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
     * Determine whether the user has selected Closed for the year being edited.
     */
    #[Computed]
    public function isClosingSelected(): bool
    {
        return $this->editingId !== null && $this->form->status === AcademicYearStatus::Closed->value;
    }

    /**
     * Determine whether saving with the selected status will switch the school's current year.
     */
    #[Computed]
    public function willSwitchCurrentYear(): bool
    {
        return $this->form->status === AcademicYearStatus::Current->value
            && ($this->editingId === null || ! $this->editingWasCurrent);
    }

    /**
     * Format the end date as dd/mm/yyyy for the warning shown when selecting Current on a year that has already ended.
     */
    #[Computed]
    public function endedWarningDate(): ?string
    {
        return $this->form->endedWarningDate(CurrentSchool::getOrFail()->today());
    }

    /**
     * Get today's YYYY-MM-DD date in India Standard Time for client-side warning checks.
     */
    #[Computed]
    public function schoolTodayDate(): string
    {
        return CurrentSchool::getOrFail()->today()->toDateString();
    }

    /**
     * Persist a new academic year inside the current school.
     */
    private function createNewAcademicYear(User $actor, CreateAcademicYear $createAcademicYear): bool
    {
        $this->authorize('create', AcademicYear::class);

        try {
            $createdYear = $createAcademicYear->handle($actor, $this->form->payload());
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return false;
        }

        if ($createdYear->is_current) {
            $this->dispatch(AcademicYears::ACADEMIC_YEAR_UPDATED_EVENT);
        }

        Flux::toast(variant: 'success', text: __('Academic year created.'));

        return true;
    }

    /**
     * Persist edits or closing confirmation for the locked academic year target.
     */
    private function updateExistingAcademicYear(User $actor, UpdateAcademicYear $updateAcademicYear): bool
    {
        $this->authorize('create', AcademicYear::class);

        $academicYear = null;

        try {
            $academicYear = $this->findSchoolAcademicYearOrFail($this->editingId);
            $this->authorize('update', $academicYear);

            if ($academicYear->isClosed()) {
                $this->handleClosedYearConflict();

                return false;
            }

            $wasCurrent = $academicYear->is_current;
            $wasName = $academicYear->name;

            $updatedYear = $updateAcademicYear->handle(
                $actor,
                $academicYear,
                $this->form->payload($this->editingVersion),
            );
        } catch (ModelNotFoundException) {
            $this->resetForm();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This academic year is no longer available.'));

            return false;
        } catch (ValidationException $exception) {
            if (in_array(__(UpdateAcademicYear::CLOSED_YEAR_MESSAGE), $exception->errors()['academic_year'] ?? [], true)) {
                $this->handleClosedYearConflict();

                return false;
            }

            if (array_key_exists('academic_year', $exception->errors())) {
                $this->clearComputedCaches();
                $this->form->applyValidationException($exception);

                return false;
            }

            if (
                ! $this->isNameLocked
                && $academicYear instanceof AcademicYear
                && in_array(__(UpdateAcademicYear::LINKED_NAME_LOCKED_MESSAGE), $exception->errors()['name'] ?? [], true)
            ) {
                $this->isNameLocked = true;

                if ($this->editingOriginalName !== null) {
                    $this->form->name = $this->editingOriginalName;
                }
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        if ($wasCurrent !== $updatedYear->is_current || ($updatedYear->is_current && $wasName !== $updatedYear->name)) {
            $this->dispatch(AcademicYears::ACADEMIC_YEAR_UPDATED_EVENT);
        }

        Flux::toast(
            variant: 'success',
            text: $updatedYear->isClosed()
                ? __('Academic year closed.')
                : __('Academic year updated.'),
        );

        return true;
    }

    /**
     * Close the modal and refresh table state when an academic year is already closed.
     */
    private function handleClosedYearConflict(): void
    {
        $this->resetForm();
        $this->clearComputedCaches();
        Flux::toast(variant: 'danger', text: __(UpdateAcademicYear::CLOSED_YEAR_MESSAGE));
    }

    /**
     * Clear modal-specific computed caches before re-rendering.
     */
    protected function clearModalComputedCaches(): void
    {
        unset(
            $this->statusOptions,
            $this->isClosingSelected,
            $this->willSwitchCurrentYear,
            $this->endedWarningDate,
            $this->schoolTodayDate,
        );
    }

    /**
     * Determine whether selecting the Current lifecycle status should be exposed in the modal.
     */
    private function canSelectCurrentStatus(): bool
    {
        if ($this->editingId !== null && $this->editingWasCurrent) {
            return true;
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        $targetYear = $this->editingId !== null
            ? $this->academicYears->firstWhere('id', $this->editingId)
            : null;

        if (! $targetYear instanceof AcademicYear) {
            $schoolId = CurrentSchool::id();

            if ($schoolId === null) {
                return false;
            }

            $targetYear = new AcademicYear;
            $targetYear->school_id = $schoolId;
        }

        return $user->can('makeCurrent', $targetYear);
    }

    /**
     * Resolve an academic year from the current school or abort cleanly if tampered input is not a valid ULID.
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

    /**
     * Clear all component computed property caches.
     */
    abstract protected function clearComputedCaches(): void;
}
