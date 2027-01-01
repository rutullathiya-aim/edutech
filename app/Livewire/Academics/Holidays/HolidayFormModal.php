<?php

namespace App\Livewire\Academics\Holidays;

use App\Actions\Holidays\CreateHoliday;
use App\Actions\Holidays\UpdateHoliday;
use App\Enums\HolidayType;
use App\Livewire\Forms\HolidayForm;
use App\Models\AcademicYear;
use App\Models\Holiday;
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
 * Create and edit modal for school holidays, embedded by the Holidays tab.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal,
 * never the holidays table. The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads
 * its data on HOLIDAYS_CHANGED_EVENT.
 *
 * @property-read bool $canCreate
 * @property-read list<HolidayType> $typeOptions
 */
class HolidayFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a holiday, with an `academicYearId` parameter.
     */
    public const string OPEN_CREATE_EVENT = 'open-holiday-create';

    /**
     * Browser event that opens the modal to edit a holiday, with a `holidayId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-holiday-edit';

    /**
     * Browser event dispatched when holiday data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string HOLIDAYS_CHANGED_EVENT = 'holidays-changed';

    /** Server-locked ULID of the holiday being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Server-locked ULID of the academic year the holiday belongs to. */
    #[Locked]
    public ?string $academicYearId = null;

    /** Server-locked academic year name shown in the modal subheading. */
    #[Locked]
    public ?string $academicYearName = null;

    /** Server-locked first date (YYYY-MM-DD) the date pickers allow. */
    #[Locked]
    public ?string $academicYearStartsOn = null;

    /** Server-locked last date (YYYY-MM-DD) the date pickers allow. */
    #[Locked]
    public ?string $academicYearEndsOn = null;

    public HolidayForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize holiday access on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Holiday::class);
    }

    /**
     * Clear the form when the modal closes, or block a tampered client open that has no authorized target.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || $this->academicYearId === null || ($this->editingId === null && ! $this->canCreate)) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add a holiday to an open academic year of the current school.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(mixed $academicYearId): void
    {
        abort_unless($this->canCreate, 403);

        $academicYear = $this->findSchoolAcademicYearOrFail($academicYearId);

        if ($academicYear->isClosed()) {
            $this->closeAfterConflict(__(CreateHoliday::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();
        $this->useAcademicYear($academicYear);
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a holiday in the current school, checking manageAny (403) before the ID (404).
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $holidayId): void
    {
        $this->authorize('manageAny', Holiday::class);

        $holiday = $this->findSchoolHolidayOrFail($holidayId);

        $this->authorize('update', $holiday);

        if ($holiday->academicYear->isClosed()) {
            $this->closeAfterConflict(__(UpdateHoliday::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();
        $this->useAcademicYear($holiday->academicYear);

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

        if ($saved) {
            $this->resetForm();
            $this->dispatch(self::HOLIDAYS_CHANGED_EVENT);
        }
    }

    /**
     * Determine whether the authenticated user may add holidays.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Holiday::class) ?? false;
    }

    /**
     * Get the holiday type options.
     *
     * @return list<HolidayType>
     */
    #[Computed]
    public function typeOptions(): array
    {
        return HolidayType::cases();
    }

    /**
     * Render the holiday create/edit modal.
     */
    public function render(): View
    {
        return view('livewire.academics.holidays.holiday-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset([
            'editingId',
            'editingVersion',
            'academicYearId',
            'academicYearName',
            'academicYearStartsOn',
            'academicYearEndsOn',
        ]);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;
    }

    /**
     * Lock the academic year the modal adds to or edits within.
     */
    private function useAcademicYear(AcademicYear $academicYear): void
    {
        $this->academicYearId = $academicYear->id;
        $this->academicYearName = $academicYear->name;
        $this->academicYearStartsOn = $academicYear->starts_on->toDateString();
        $this->academicYearEndsOn = $academicYear->ends_on->toDateString();
    }

    /**
     * Persist a new holiday in the locked academic year.
     */
    private function createNewHoliday(User $actor, CreateHoliday $createHoliday): bool
    {
        abort_unless($this->canCreate, 403);

        try {
            $createHoliday->handle($actor, $this->form->payload($this->academicYearId ?? ''));
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add holidays.'));

            return false;
        } catch (ValidationException $exception) {
            if (in_array(__(CreateHoliday::CLOSED_YEAR_MESSAGE), $exception->errors()['academic_year_id'] ?? [], true)) {
                $this->closeAfterConflict(__(CreateHoliday::CLOSED_YEAR_MESSAGE));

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
        try {
            $holiday = $this->findSchoolHolidayOrFail($this->editingId);

            $updatedHoliday = $updateHoliday->handle(
                $actor,
                $holiday,
                $this->form->payload($holiday->academic_year_id, $this->editingVersion),
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this holiday.'));

            return false;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This holiday no longer exists.'));

            return false;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (in_array(__(UpdateHoliday::CLOSED_YEAR_MESSAGE), $errors['academic_year_id'] ?? [], true)) {
                $this->closeAfterConflict(__(UpdateHoliday::CLOSED_YEAR_MESSAGE));

                return false;
            }

            // A record-level error means the holiday changed elsewhere, so the tab re-reads it too.
            if (array_key_exists('holiday', $errors)) {
                $this->dispatch(self::HOLIDAYS_CHANGED_EVENT);
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        if ($updatedHoliday->versionToken() === $this->editingVersion) {
            Flux::toast(text: __('No changes to save.'));

            return true;
        }

        Flux::toast(variant: 'success', text: __('Holiday updated.'));

        return true;
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::HOLIDAYS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve an academic year from the current school or abort cleanly for tampered input.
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
            ->firstOrFail(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'closed_at']);
    }

    /**
     * Resolve a holiday belonging to the current school or abort cleanly for tampered input.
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
            ->with('academicYear:id,school_id,name,starts_on,ends_on,closed_at')
            ->firstOrFail();
    }
}
