<?php

namespace App\Livewire\Academics;

use App\Actions\Attendance\UpdateWeeklyOffDays;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Configure school-level attendance and calendar settings inside Academics.
 *
 * @property-read School $school
 * @property-read array<int, string> $weekdayOptions
 */
class Settings extends Component
{
    /** Server-locked optimistic-concurrency token for weekly off days updates. */
    #[Locked]
    public ?string $editingVersion = null;

    /**
     * Selected ISO-8601 weekday numbers (1 = Monday .. 7 = Sunday) mapped to boolean toggles.
     *
     * Typed mixed because it is bound with wire:model, so a tampered payload is ignored instead of failing hydration.
     */
    public mixed $weeklyOffMap = [];

    /**
     * Re-authorize attendance settings access on every Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('manageSettings', School::class);
    }

    /**
     * Load the school's current weekly off days on initial mount.
     */
    public function mount(): void
    {
        $school = $this->school;
        $this->editingVersion = $school->weeklyOffDaysVersionToken();
        $this->syncWeeklyOffMap($school->weeklyOffDays());
    }

    /**
     * Save the school's configured weekly off days.
     */
    public function save(UpdateWeeklyOffDays $updateWeeklyOffDays): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $weeklyOffMap = is_array($this->weeklyOffMap) ? $this->weeklyOffMap : [];
        $selectedDays = [];

        foreach (array_keys($this->weekdayOptions) as $dayNumber) {
            if (($weeklyOffMap[$dayNumber] ?? false) === true) {
                $selectedDays[] = $dayNumber;
            }
        }

        try {
            $updatedSchool = $updateWeeklyOffDays->handle($actor, $selectedDays, $this->editingVersion);
        } catch (ValidationException $exception) {
            // A record-level error means the settings changed elsewhere, so reload the saved days and version.
            if (array_key_exists('school', $exception->errors())) {
                $freshSchool = $this->school->fresh();

                if ($freshSchool instanceof School) {
                    CurrentSchool::set($freshSchool);
                    unset($this->school);
                    $this->editingVersion = $freshSchool->weeklyOffDaysVersionToken();
                    $this->syncWeeklyOffMap($freshSchool->weeklyOffDays());
                }
            }

            throw $exception;
        }

        unset($this->school);
        $this->editingVersion = $updatedSchool->weeklyOffDaysVersionToken();
        $this->syncWeeklyOffMap($updatedSchool->weeklyOffDays());

        Flux::toast(
            variant: 'success',
            text: __('Weekly off days updated.'),
        );
    }

    /**
     * Get the current school tenant.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get the ordered ISO-8601 weekday labels keyed by weekday number (1 = Monday .. 7 = Sunday).
     *
     * @return array<int, string>
     */
    #[Computed]
    public function weekdayOptions(): array
    {
        return [
            1 => __('Monday'),
            2 => __('Tuesday'),
            3 => __('Wednesday'),
            4 => __('Thursday'),
            5 => __('Friday'),
            6 => __('Saturday'),
            7 => __('Sunday'),
        ];
    }

    /**
     * Render the academics settings view.
     */
    public function render(): View
    {
        return view('livewire.academics.settings');
    }

    /**
     * Sync the checkbox map state from a list of ISO weekday integers.
     *
     * @param  list<int>  $weeklyOffDays
     */
    private function syncWeeklyOffMap(array $weeklyOffDays): void
    {
        $map = [];

        foreach (array_keys($this->weekdayOptions) as $dayNumber) {
            $map[$dayNumber] = in_array($dayNumber, $weeklyOffDays, true);
        }

        $this->weeklyOffMap = $map;
    }
}
