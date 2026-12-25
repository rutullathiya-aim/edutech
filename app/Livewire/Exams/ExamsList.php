<?php

namespace App\Livewire\Exams;

use App\Livewire\Academics\Concerns\InteractsWithAcademicYearSelector;
use App\Models\AcademicYear;
use App\Models\Exam;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List the exams of one academic year; adding happens in the embedded ExamFormModal and setup on each exam's page.
 *
 * @property-read Collection<int, Exam> $exams
 * @property-read bool $canCreate
 */
class ExamsList extends Component
{
    use InteractsWithAcademicYearSelector;

    /**
     * Re-verify exam setup access on mount and every subsequent Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewSetup', Exam::class);
    }

    /**
     * Re-read the exams after the exam modal saved.
     */
    #[On(ExamFormModal::CHANGED_EVENT)]
    public function refreshExams(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Load the selected year's exams with their classes and the span of their paper dates.
     *
     * @return Collection<int, Exam>
     */
    #[Computed]
    public function exams(): Collection
    {
        $selectedYear = $this->selectedAcademicYear;

        if (! $selectedYear instanceof AcademicYear) {
            return new Collection;
        }

        return Exam::query()
            ->where('academic_year_id', $selectedYear->id)
            ->with([
                'examClasses:id,school_id,exam_id,class_id',
                'examClasses.schoolClass:id,school_id,name,sort_order',
            ])
            ->withCount('papers')
            ->withMin('papers', 'exam_date')
            ->withMax('papers', 'exam_date')
            ->ordered()
            ->get();
    }

    /**
     * Determine whether the current user can add exams.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Exam::class) ?? false;
    }

    /**
     * Render the exams tab panel.
     */
    public function render(): View
    {
        return view('livewire.exams.exams-list');
    }

    /**
     * Invalidate all cached computed properties after a year change or an exam change.
     */
    protected function clearComputedCaches(): void
    {
        $this->clearAcademicYearSelectorCaches();

        unset($this->exams, $this->canCreate);
    }
}
