<?php

namespace App\Livewire\Academics\Concerns;

use App\Models\AcademicYear;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/**
 * Academic year picker shared by Academics tabs whose records belong to one academic year.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 */
trait InteractsWithAcademicYearSelector
{
    /** Selected academic year ULID. Not locked because it is bound with wire:model.live. */
    public mixed $academic_year_id = '';

    /** Tracks null lookups because Livewire's computed cache would otherwise re-resolve null within a request. */
    private bool $selectedAcademicYearLoaded = false;

    private ?AcademicYear $resolvedSelectedAcademicYear = null;

    /**
     * Select the current academic year, or the most recent one, on initial load.
     */
    public function mountInteractsWithAcademicYearSelector(): void
    {
        $defaultYear = $this->academicYears->firstWhere('is_current', true)
            ?? $this->academicYears->first();

        $this->academic_year_id = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';
    }

    /**
     * Clear cached state and stale validation errors when switching academic years.
     */
    public function updatedAcademicYearId(): void
    {
        $this->resetValidation();
        $this->clearComputedCaches();
    }

    /**
     * Get the current school's academic years with the current year first.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'starts_on', 'is_current', 'closed_at'])
            ->orderByDesc('is_current')
            ->ordered()
            ->get();
    }

    /**
     * Get the selected academic year, or null for a missing or tampered selection.
     */
    #[Computed]
    public function selectedAcademicYear(): ?AcademicYear
    {
        if (! $this->selectedAcademicYearLoaded) {
            $yearId = is_string($this->academic_year_id) ? trim($this->academic_year_id) : '';
            $this->resolvedSelectedAcademicYear = $yearId !== '' && Str::isUlid($yearId)
                ? $this->academicYears->firstWhere('id', $yearId)
                : null;
            $this->selectedAcademicYearLoaded = true;
        }

        return $this->resolvedSelectedAcademicYear;
    }

    /**
     * Determine whether the selected academic year is closed and therefore read-only.
     */
    #[Computed]
    public function isSelectedYearClosed(): bool
    {
        return $this->selectedAcademicYear?->isClosed() ?? false;
    }

    /**
     * Forget the cached academic years and selection so the next access re-reads them.
     */
    protected function clearAcademicYearSelectorCaches(): void
    {
        $this->selectedAcademicYearLoaded = false;
        $this->resolvedSelectedAcademicYear = null;

        unset($this->academicYears, $this->selectedAcademicYear, $this->isSelectedYearClosed);
    }

    /**
     * Clear all component computed property caches.
     */
    abstract protected function clearComputedCaches(): void;
}
