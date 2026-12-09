<?php

namespace App\Livewire\Setup;

use App\Actions\Attendance\AddHoliday;
use App\Actions\Attendance\RemoveHoliday;
use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Configure school holidays within each academic year.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 * @property-read bool $canCreate
 * @property-read bool $canActOnRows
 * @property-read bool $canManage
 * @property-read Collection<int, Holiday> $holidays
 */
class Holidays extends Component
{
    public string $academic_year_id = '';

    public mixed $date = '';

    public mixed $name = '';

    private bool $selectedAcademicYearLoaded = false;

    private ?AcademicYear $resolvedSelectedAcademicYear = null;

    /**
     * Re-verify holiday-view permission on mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Holiday::class);
    }

    /**
     * Pre-select the current or most recent academic year on initial load.
     */
    public function mount(): void
    {
        $defaultYear = $this->academicYears->firstWhere('is_current', true)
            ?? $this->academicYears->first();

        $this->academic_year_id = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';
    }

    /**
     * Clear cached computed state and validation errors when switching academic years.
     */
    public function updatedAcademicYearId(): void
    {
        $this->resetValidation();
        $this->clearComputedCaches();
    }

    /**
     * Add a new holiday to the currently selected open academic year.
     */
    public function addHoliday(AddHoliday $addHoliday): void
    {
        $this->authorize('create', Holiday::class);

        $selectedYear = $this->selectedAcademicYear;

        if (! $selectedYear instanceof AcademicYear) {
            Flux::toast(variant: 'danger', text: __('Create an academic year before adding holidays.'));

            return;
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        if (! is_string($this->date) || ! is_string($this->name)) {
            throw ValidationException::withMessages([
                'date' => __('Please provide valid holiday details.'),
            ]);
        }

        $addHoliday->handle($actor, $selectedYear, $this->date, $this->name);

        $this->reset('date', 'name');
        $this->resetValidation();
        $this->clearComputedCaches();

        Flux::toast(
            variant: 'success',
            text: __('Holiday added.'),
        );
    }

    /**
     * Remove a planned holiday from the selected open academic year.
     */
    public function removeHoliday(mixed $holidayId, RemoveHoliday $removeHoliday): void
    {
        $holiday = $this->findSchoolHolidayOrFail($holidayId);
        $this->authorize('delete', $holiday);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $removeHoliday->handle($actor, $holiday);
        } catch (ModelNotFoundException) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This holiday no longer exists.'));

            return;
        }

        $this->resetValidation();
        $this->clearComputedCaches();

        Flux::toast(
            variant: 'success',
            text: __('Holiday removed.'),
        );
    }

    /**
     * Get all academic years in the current school ordered with active years first.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->get();
    }

    /**
     * Get the currently selected academic year, memoizing null safely within the request.
     */
    #[Computed]
    public function selectedAcademicYear(): ?AcademicYear
    {
        if (! $this->selectedAcademicYearLoaded) {
            $this->resolvedSelectedAcademicYear = $this->academic_year_id !== '' && Str::isUlid($this->academic_year_id)
                ? $this->academicYears->firstWhere('id', $this->academic_year_id)
                : null;
            $this->selectedAcademicYearLoaded = true;
        }

        return $this->resolvedSelectedAcademicYear;
    }

    /**
     * Determine whether the selected academic year is closed and read-only.
     */
    #[Computed]
    public function isSelectedYearClosed(): bool
    {
        return $this->selectedAcademicYear?->isClosed() ?? false;
    }

    /**
     * Load planned holidays for the selected academic year ordered chronologically.
     *
     * @return Collection<int, Holiday>
     */
    #[Computed]
    public function holidays(): Collection
    {
        $selectedYear = $this->selectedAcademicYear;

        if (! $selectedYear instanceof AcademicYear) {
            return new Collection;
        }

        return Holiday::query()
            ->where('academic_year_id', $selectedYear->id)
            ->orderBy('date')
            ->orderBy('name')
            ->get();
    }

    /**
     * Determine whether the current user can create holidays.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Holiday::class) ?? false;
    }

    /**
     * Determine whether any displayed holiday row can be removed by the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($this->holidays as $holiday) {
            if ($user->can('delete', $holiday)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the current user can add or remove school holidays.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate;
    }

    /**
     * Render the holidays setup page.
     */
    public function render(): View
    {
        return view('livewire.setup.holidays');
    }

    /**
     * Invalidate cached computed properties after academic year change or holiday mutation.
     */
    private function clearComputedCaches(): void
    {
        $this->selectedAcademicYearLoaded = false;
        $this->resolvedSelectedAcademicYear = null;

        unset(
            $this->selectedAcademicYear,
            $this->isSelectedYearClosed,
            $this->holidays,
            $this->canActOnRows,
        );
    }

    /**
     * Resolve a holiday belonging to the current school after verifying access and ULID format.
     */
    private function findSchoolHolidayOrFail(mixed $holidayId): Holiday
    {
        $this->authorize('viewAny', Holiday::class);

        if (! is_string($holidayId) || ! Str::isUlid($holidayId)) {
            abort(404);
        }

        return Holiday::query()->findOrFail($holidayId);
    }
}
