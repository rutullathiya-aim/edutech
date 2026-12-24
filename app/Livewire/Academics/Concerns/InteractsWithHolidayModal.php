<?php

namespace App\Livewire\Academics\Concerns;

use App\Actions\Holidays\CreateHoliday;
use App\Actions\Holidays\DeleteHoliday;
use App\Actions\Holidays\UpdateHoliday;
use App\Livewire\Forms\HolidayForm;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Create, edit, and delete confirmation modal lifecycle for school holidays.
 *
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 * @property-read bool $canCreate
 * @property-read bool $canDelete
 * @property-read bool $canManage
 */
trait InteractsWithHolidayModal
{
    /** Server-locked ULID of the holiday being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Server-locked ULID of the holiday targeted for deletion. */
    #[Locked]
    public ?string $deletingId = null;

    /** Server-locked display label for the delete confirmation modal. */
    #[Locked]
    public ?string $deletingLabel = null;

    /** Server-locked optimistic-concurrency token checked on delete. */
    #[Locked]
    public ?string $deletingVersion = null;

    public HolidayForm $form;

    /** Whether the create/edit modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /** Whether the delete confirmation modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showDeleteModal = false;

    /**
     * Clear edit state and validation errors when the modal closes, or block unauthorized client opens.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if (
            $value !== true
            || ! $this->canManage
            || ($this->editingId === null && ! $this->canCreate)
            || $this->isSelectedYearClosed
        ) {
            $this->resetForm();
        }
    }

    /**
     * Clear delete confirmation state when the modal closes, or block unauthorized client opens.
     */
    public function updatedShowDeleteModal(mixed $value): void
    {
        if ($value !== true || ! $this->canDelete || $this->deletingId === null || $this->isSelectedYearClosed) {
            $this->resetDeleteModal();
        }
    }

    /**
     * Open the modal to add a new holiday in the selected open academic year.
     */
    public function openCreateModal(): void
    {
        $this->authorize('create', Holiday::class);

        $selectedYear = $this->selectedAcademicYear;

        if (! $selectedYear instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Create an academic year before adding holidays.'));

            return;
        }

        if ($selectedYear->isClosed()) {
            Flux::toast(variant: 'danger', text: __('A closed academic year is read-only.'));

            return;
        }

        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an existing holiday in the current school.
     */
    public function openEditModal(mixed $holidayId): void
    {
        // Enforce class-level manage ability (403) before validating ID format or running scoped lookup (404).
        $this->authorize('create', Holiday::class);

        $holiday = $this->findSchoolHolidayOrFail($holidayId);
        $this->authorize('update', $holiday);

        if ($holiday->academicYear->isClosed()) {
            $this->handleClosedYearConflict(__(UpdateHoliday::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();

        $this->editingId = $holiday->id;
        $this->editingVersion = $holiday->versionToken();
        $this->form->fillFromHoliday($holiday);
        $this->showFormModal = true;
    }

    /**
     * Create or update a holiday through the hardened action layer.
     */
    public function save(CreateHoliday $createHoliday, UpdateHoliday $updateHoliday): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->createNewHoliday($actor, $createHoliday)
            : $this->updateExistingHoliday($actor, $updateHoliday);

        if (! $saved) {
            return;
        }

        $this->resetForm();
        $this->clearComputedCaches();
    }

    /**
     * Open the confirmation modal before deleting a holiday in an open academic year.
     */
    public function confirmDelete(mixed $holidayId): void
    {
        // Enforce class-level delete ability (403) before validating ID format or running scoped lookup (404).
        $this->authorize('delete', Holiday::class);

        $holiday = $this->findSchoolHolidayOrFail($holidayId);
        $this->authorize('delete', $holiday);

        if ($holiday->academicYear->isClosed()) {
            $this->handleClosedYearConflict(__(DeleteHoliday::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->deletingId = $holiday->id;
        $this->deletingLabel = "{$holiday->name} ({$holiday->formattedDateRange()})";
        $this->deletingVersion = $holiday->versionToken();
        $this->showDeleteModal = true;
    }

    /**
     * Delete the holiday targeted by the confirmation modal in an open academic year.
     */
    public function delete(DeleteHoliday $deleteHoliday): void
    {
        $this->authorize('delete', Holiday::class);

        if ($this->deletingId === null) {
            $this->resetDeleteModal();

            return;
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $holiday = $this->findSchoolHolidayOrFail($this->deletingId);
            $this->authorize('delete', $holiday);
            $deleteHoliday->handle($actor, $holiday, $this->deletingVersion);
        } catch (ModelNotFoundException) {
            $this->resetDeleteModal();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This holiday no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $this->resetDeleteModal();
            $this->clearComputedCaches();

            $message = collect($exception->errors())->flatten()->first();
            Flux::toast(variant: 'danger', text: is_string($message) ? $message : __('Unable to remove holiday.'));

            return;
        }

        $this->resetDeleteModal();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Holiday removed.'));
    }

    /**
     * Cancel and reset the holiday form modal state.
     */
    public function cancel(): void
    {
        $this->resetForm();
    }

    /**
     * Cancel and reset the delete confirmation modal state.
     */
    public function cancelDelete(): void
    {
        $this->resetDeleteModal();
    }

    /**
     * Clear form inputs, editing target, and validation state.
     */
    public function resetForm(): void
    {
        $this->reset([
            'editingId',
            'editingVersion',
        ]);
        $this->form->resetState();
        $this->resetValidation();
        $this->showFormModal = false;
    }

    /**
     * Clear pending delete confirmation state.
     */
    public function resetDeleteModal(): void
    {
        $this->reset(['deletingId', 'deletingLabel', 'deletingVersion']);
        $this->showDeleteModal = false;
    }

    /**
     * Persist a new holiday in the selected academic year.
     */
    private function createNewHoliday(User $actor, CreateHoliday $createHoliday): bool
    {
        $this->authorize('create', Holiday::class);

        try {
            $academicYearId = is_string($this->academic_year_id) ? $this->academic_year_id : '';
            $createHoliday->handle($actor, $this->form->payload($academicYearId));
        } catch (ValidationException $exception) {
            if (in_array(__(CreateHoliday::CLOSED_YEAR_MESSAGE), $exception->errors()['academic_year_id'] ?? [], true)) {
                $this->handleClosedYearConflict(__(CreateHoliday::CLOSED_YEAR_MESSAGE));

                return false;
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Holiday added.'));

        return true;
    }

    /**
     * Persist edits to the locked holiday target while preserving concurrency and date-bound rules.
     */
    private function updateExistingHoliday(User $actor, UpdateHoliday $updateHoliday): bool
    {
        $this->authorize('create', Holiday::class);

        try {
            $holiday = $this->findSchoolHolidayOrFail($this->editingId);
            $this->authorize('update', $holiday);

            if ($holiday->academicYear->isClosed()) {
                $this->handleClosedYearConflict(__(UpdateHoliday::CLOSED_YEAR_MESSAGE));

                return false;
            }

            $updateHoliday->handle(
                $actor,
                $holiday,
                $this->form->payload($holiday->academic_year_id, $this->editingVersion),
            );
        } catch (ModelNotFoundException) {
            $this->resetForm();
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This holiday no longer exists.'));

            return false;
        } catch (ValidationException $exception) {
            if (in_array(__(UpdateHoliday::CLOSED_YEAR_MESSAGE), $exception->errors()['academic_year_id'] ?? [], true)) {
                $this->handleClosedYearConflict(__(UpdateHoliday::CLOSED_YEAR_MESSAGE));

                return false;
            }

            if (array_key_exists('holiday', $exception->errors())) {
                $this->clearComputedCaches();
                $this->form->applyValidationException($exception);

                return false;
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Holiday updated.'));

        return true;
    }

    /**
     * Close the modal and refresh table state when a holiday's academic year is already closed.
     */
    private function handleClosedYearConflict(string $message): void
    {
        $this->resetForm();
        $this->clearComputedCaches();
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a holiday belonging to the current school or abort cleanly if tampered input is not a valid ULID.
     *
     * @throws ModelNotFoundException<Holiday>
     */
    private function findSchoolHolidayOrFail(mixed $holidayId): Holiday
    {
        $trimmedId = is_string($holidayId) ? trim($holidayId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Holiday::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->with('academicYear:id,school_id,name,closed_at')
            ->firstOrFail();
    }

    /**
     * Clear all component computed property caches.
     */
    abstract protected function clearComputedCaches(): void;
}
