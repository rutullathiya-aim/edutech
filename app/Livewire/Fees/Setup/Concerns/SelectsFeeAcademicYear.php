<?php

namespace App\Livewire\Fees\Setup\Concerns;

use App\Models\AcademicYear;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Academic year picker, kept in the `year` query string, shared by fee setup tabs whose records belong to one year.
 *
 * @property-read Collection<int, AcademicYear> $academicYears
 * @property-read AcademicYear|null $selectedAcademicYear
 * @property-read bool $isSelectedYearClosed
 */
trait SelectsFeeAcademicYear
{
    /** Selected academic year ULID. Not locked because it is bound with wire:model.live. */
    #[Url(as: 'year', except: '')]
    public mixed $academic_year_id = '';

    /** Tracks null lookups because Livewire's computed cache would otherwise re-resolve null within a request. */
    private bool $selectedAcademicYearLoaded = false;

    private ?AcademicYear $resolvedSelectedAcademicYear = null;

    /**
     * Get the current school's academic years with the current year first.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'closed_at'])
            ->orderByDesc('is_current')
            ->ordered()
            ->get();
    }

    /**
     * Get the selected academic year, or null when the school has none.
     */
    #[Computed]
    public function selectedAcademicYear(): ?AcademicYear
    {
        if (! $this->selectedAcademicYearLoaded) {
            $yearId = is_string($this->academic_year_id) ? $this->academic_year_id : '';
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
     * Keep a valid year selection, otherwise select the current academic year or the most recent one.
     *
     * Components call this from mount(), which Livewire runs before trait mount hooks.
     */
    protected function normalizeAcademicYearId(): void
    {
        $yearId = is_string($this->academic_year_id) ? trim($this->academic_year_id) : '';

        if ($yearId === '' || ! $this->academicYears->contains('id', $yearId)) {
            $defaultYear = $this->academicYears->firstWhere('is_current', true) ?? $this->academicYears->first();
            $yearId = $defaultYear instanceof AcademicYear ? $defaultYear->id : '';
        }

        $this->academic_year_id = $yearId;
        $this->clearAcademicYearSelectorCaches();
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
}
