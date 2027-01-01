<?php

namespace App\Livewire\Concerns;

use App\Models\SchoolClass;
use App\Models\Section;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;

/**
 * Shared class and section filters for attendance tables with `$classFilter` and `$sectionFilter` properties.
 *
 * The section filter offers only the sections of the chosen class, and resets when the class changes.
 */
trait FiltersByClassAndSection
{
    /**
     * List the sections the filters may choose from, with their classes loaded.
     *
     * @return Collection<int, Section>
     */
    abstract protected function filterableSections(): Collection;

    /**
     * Forget filter-dependent computed values after a filter changes.
     */
    abstract private function clearFilterCaches(): void;

    /**
     * List the classes of the filterable sections, in section order.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function classOptions(): Collection
    {
        $classes = new Collection;

        foreach ($this->filterableSections() as $section) {
            if (! $classes->contains('id', $section->class_id)) {
                $classes->push($section->schoolClass);
            }
        }

        return $classes;
    }

    /**
     * List the sections of the chosen class, or none until a class is chosen.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function classSectionOptions(): Collection
    {
        $classId = $this->normalizedClassFilter();

        if ($classId === null) {
            return new Collection;
        }

        return $this->filterableSections()->where('class_id', $classId)->values();
    }

    /**
     * Determine whether there is more than one section to filter between.
     */
    #[Computed]
    public function showsClassSectionFilters(): bool
    {
        return $this->filterableSections()->count() > 1;
    }

    public function updatedClassFilter(): void
    {
        $this->classFilter = $this->normalizedClassFilter() ?? '';
        $this->sectionFilter = '';
        unset($this->classSectionOptions);
        $this->clearFilterCaches();
    }

    public function updatedSectionFilter(): void
    {
        $this->sectionFilter = $this->normalizedSectionFilter() ?? '';
        $this->clearFilterCaches();
    }

    /**
     * Drop a class or section that is no longer offered, after mount or a date change.
     */
    protected function normalizeClassSectionFilters(): void
    {
        unset($this->classOptions, $this->classSectionOptions, $this->showsClassSectionFilters);

        $this->classFilter = $this->normalizedClassFilter() ?? '';
        $this->sectionFilter = $this->normalizedSectionFilter() ?? '';
    }

    /**
     * Accept only a class offered in the class filter.
     */
    protected function normalizedClassFilter(): ?string
    {
        $classId = is_string($this->classFilter) ? trim($this->classFilter) : '';

        return $classId !== '' && $this->classOptions->contains('id', $classId) ? $classId : null;
    }

    /**
     * Accept only a section of the chosen class.
     */
    protected function normalizedSectionFilter(): ?string
    {
        $sectionId = is_string($this->sectionFilter) ? trim($this->sectionFilter) : '';

        return $sectionId !== '' && $this->classSectionOptions->contains('id', $sectionId) ? $sectionId : null;
    }

    /**
     * Get the section IDs the filters allow, keyed for lookup, or null when no class is chosen.
     *
     * @return array<string, true>|null
     */
    protected function filteredSectionIds(): ?array
    {
        $sectionId = $this->normalizedSectionFilter();

        if ($sectionId !== null) {
            return [$sectionId => true];
        }

        if ($this->normalizedClassFilter() === null) {
            return null;
        }

        return array_fill_keys($this->classSectionOptions->modelKeys(), true);
    }

    /**
     * Determine whether a class or section is chosen.
     */
    protected function hasClassSectionFilter(): bool
    {
        return $this->normalizedClassFilter() !== null;
    }
}
