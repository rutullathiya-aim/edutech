<?php

namespace App\Livewire\Exams;

use App\Actions\Exams\Data\SectionResults;
use App\Actions\Exams\ExportExamResults;
use App\Actions\Exams\ResolveSectionResults;
use App\Enums\ExamsTab;
use App\Models\Exam;
use App\Models\Section;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One section's results in an exam: each student's marks and grade per subject, then their total, percentage, grade,
 * and result, with a download for Excel.
 *
 * Snapshot state holds only the two IDs. Results are worked out from the saved marks on every request.
 *
 * @property-read Exam $exam
 * @property-read Section $section
 * @property-read SectionResults $results
 * @property-read bool $canViewSetup
 * @property-read string $examsUrl
 */
class Results extends Component
{
    #[Locked]
    public string $examId = '';

    #[Locked]
    public string $sectionId = '';

    /**
     * Re-verify that the user may still see these results on every Livewire request.
     */
    public function boot(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('viewAny', Exam::class)) {
            abort(403);
        }

        if ($this->sectionId !== '' && ! $actor->can('viewResults', [$this->exam, $this->section])) {
            abort(403);
        }
    }

    /**
     * Validate the route parameters and resolve the results.
     *
     * Records outside the current school, a section the exam does not cover, and results the user may not see are all
     * a 404, so another class's results look the same as missing ones.
     */
    public function mount(string $exam, string $section): void
    {
        $actor = $this->actor();

        if (! Str::isUlid($exam) || ! Str::isUlid($section)) {
            abort(404);
        }

        $this->examId = $exam;
        $this->sectionId = $section;

        if (! $actor->can('viewResults', [$this->exam, $this->section])) {
            abort(404);
        }

        // Resolve now so a section whose class the exam does not cover is a 404 before the first render.
        abort_unless($this->results->examClass->exists, 404);
    }

    /**
     * Download the section's results as an XLSX file.
     */
    public function export(ExportExamResults $exporter): ?StreamedResponse
    {
        $actor = $this->actor();

        try {
            return $exporter->toDownloadResponse($actor, $this->exam, $this->section);
        } catch (ModelNotFoundException) {
            Flux::toast(variant: 'danger', text: __('This class is no longer in the exam.'));

            return null;
        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first();
            Flux::toast(variant: 'danger', text: $message !== '' ? $message : __('Unable to download the results.'));

            return null;
        }
    }

    /**
     * Load the exam with its academic year and who locked it.
     */
    #[Computed]
    public function exam(): Exam
    {
        return Exam::query()
            ->with(['academicYear:id,school_id,name,starts_on,ends_on,closed_at', 'lockedBy:id,name'])
            ->whereKey($this->examId)
            ->firstOrFail();
    }

    /**
     * Load the section with its class.
     */
    #[Computed]
    public function section(): Section
    {
        return Section::query()
            ->with('schoolClass:id,school_id,name')
            ->whereKey($this->sectionId)
            ->firstOrFail();
    }

    /**
     * Work out every student's results from the saved marks.
     */
    #[Computed]
    public function results(): SectionResults
    {
        return app(ResolveSectionResults::class)->handle($this->exam, $this->section);
    }

    /**
     * Determine whether the user may open the exam's page, for the breadcrumbs.
     */
    #[Computed]
    public function canViewSetup(): bool
    {
        return auth()->user()?->can('viewSetup', Exam::class) ?? false;
    }

    /**
     * Get the Exams page the breadcrumbs lead back to: the exams list, or the marks entry tab for class teachers.
     */
    #[Computed]
    public function examsUrl(): string
    {
        $parameters = ['school' => CurrentSchool::idOrFail()];

        if (! $this->canViewSetup) {
            $parameters['tab'] = ExamsTab::MarksEntry->value;
        }

        return route('exams.index', $parameters);
    }

    /**
     * Render the results page.
     */
    public function render(): View
    {
        return view('livewire.exams.results')->title(__(':exam results · :section', [
            'exam' => $this->exam->name,
            'section' => $this->section->schoolClass->name.' – '.$this->section->name,
        ]));
    }

    /**
     * Get the signed-in user or stop the request.
     */
    private function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }
}
