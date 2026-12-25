<?php

namespace App\Livewire\Exams;

use App\Livewire\Academics\Concerns\InteractsWithAcademicYearSelector;
use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\ExamClass;
use App\Models\ExamPaper;
use App\Models\Section;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Queries\ExamMarksProgressQuery;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * The signed-in user's marks to enter in one academic year: each paper of each section they teach, with its progress.
 *
 * A class teacher gets every paper of their section and its results; a subject teacher gets the papers of the subjects
 * assigned to them in each section on Academics > Subject teachers. Managers reach every other sheet from the exam's page.
 *
 * @phpstan-type MarksEntryRow array{section: Section, paper: ExamPaper, entered: int, total: int}
 * @phpstan-type MarksEntryGroup array{exam: Exam, rows: list<MarksEntryRow>, resultSections: list<Section>}
 *
 * @property-read list<MarksEntryGroup> $entryGroups
 * @property-read bool $canViewSetup
 */
class MarksEntry extends Component
{
    use InteractsWithAcademicYearSelector;

    /**
     * Re-verify marks entry access on mount and every subsequent Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('enterAnyMarks', Exam::class);
    }

    /**
     * Group the papers the user teaches by exam, newest exam first, with how many students have their marks entered.
     *
     * @return list<MarksEntryGroup>
     */
    #[Computed]
    public function entryGroups(): array
    {
        $selectedYear = $this->selectedAcademicYear;
        $user = auth()->user();

        if (! $selectedYear instanceof AcademicYear || ! $user instanceof User) {
            return [];
        }

        $assignedSubjectIds = $this->assignedSubjectIdsBySection($user, $selectedYear);
        $sections = $this->taughtSections($user, $selectedYear, array_keys($assignedSubjectIds));

        if ($sections->isEmpty()) {
            return [];
        }

        $classIds = $sections->pluck('class_id')->unique()->values()->all();

        $exams = Exam::query()
            ->where('academic_year_id', $selectedYear->id)
            ->with([
                'examClasses' => static fn ($query) => $query->whereIn('class_id', $classIds),
                'examClasses.papers' => static fn ($query) => $query->orderByRaw('exam_date IS NULL')->orderBy('exam_date')->orderBy('created_at'),
                'examClasses.papers.subject:id,school_id,name',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        /** @var list<array{exam: Exam, section: Section, paper: ExamPaper}> $taughtPapers */
        $taughtPapers = [];

        /** @var array<string, list<Section>> $resultSections Exam ULID => sections whose results the user may see */
        $resultSections = [];

        foreach ($exams as $exam) {
            $examClassesByClass = $exam->examClasses->keyBy('class_id');

            foreach ($sections as $section) {
                $examClass = $examClassesByClass->get($section->class_id);

                if (! $examClass instanceof ExamClass) {
                    continue;
                }

                $isClassTeacher = $section->class_teacher_user_id === $user->id;
                $subjectIds = $assignedSubjectIds[$section->id] ?? [];

                if ($isClassTeacher && $examClass->papers->isNotEmpty()) {
                    $resultSections[$exam->id][] = $section;
                }

                foreach ($examClass->papers as $paper) {
                    if ($isClassTeacher || in_array($paper->subject_id, $subjectIds, true)) {
                        $taughtPapers[] = ['exam' => $exam, 'section' => $section, 'paper' => $paper];
                    }
                }
            }
        }

        $progress = app(ExamMarksProgressQuery::class)->forPairs(
            CurrentSchool::idOrFail(),
            array_map(static fn (array $taught): array => ['section_id' => $taught['section']->id, 'paper_id' => $taught['paper']->id], $taughtPapers),
        );

        /** @var array<string, MarksEntryGroup> $groups */
        $groups = [];

        foreach ($taughtPapers as $taught) {
            $counts = $progress[$taught['section']->id][$taught['paper']->id] ?? ['entered' => 0, 'total' => 0];
            $groups[$taught['exam']->id] ??= [
                'exam' => $taught['exam'],
                'rows' => [],
                'resultSections' => $resultSections[$taught['exam']->id] ?? [],
            ];
            $groups[$taught['exam']->id]['rows'][] = [
                'section' => $taught['section'],
                'paper' => $taught['paper'],
                'entered' => $counts['entered'],
                'total' => $counts['total'],
            ];
        }

        return array_values($groups);
    }

    /**
     * Determine whether the user may open every exam's page, to point them there when they teach nothing.
     */
    #[Computed]
    public function canViewSetup(): bool
    {
        return auth()->user()?->can('viewSetup', Exam::class) ?? false;
    }

    /**
     * Render the marks entry tab panel.
     */
    public function render(): View
    {
        return view('livewire.exams.marks-entry');
    }

    /**
     * Invalidate all cached computed properties after a year change.
     */
    protected function clearComputedCaches(): void
    {
        $this->clearAcademicYearSelectorCaches();

        unset($this->entryGroups, $this->canViewSetup);
    }

    /**
     * Get the subjects assigned to the user in each section of the year.
     *
     * @return array<string, list<string>> Section ULID => subject ULIDs
     */
    private function assignedSubjectIdsBySection(User $user, AcademicYear $academicYear): array
    {
        $subjectIdsBySection = [];

        $assignments = TeachingAssignment::query()
            ->where('teacher_user_id', $user->id)
            ->whereIn('section_id', Section::query()->select('id')->where('academic_year_id', $academicYear->id))
            ->get(['id', 'school_id', 'section_id', 'subject_id']);

        foreach ($assignments as $assignment) {
            $subjectIdsBySection[$assignment->section_id][] = $assignment->subject_id;
        }

        return $subjectIdsBySection;
    }

    /**
     * Get the year's sections the user is class teacher of or teaches a subject in, in class order.
     *
     * @param  list<string>  $assignedSectionIds
     * @return Collection<int, Section>
     */
    private function taughtSections(User $user, AcademicYear $academicYear, array $assignedSectionIds): Collection
    {
        return Section::query()
            ->with('schoolClass:id,school_id,name,sort_order')
            ->where('academic_year_id', $academicYear->id)
            ->where(static fn ($query) => $query
                ->where('class_teacher_user_id', $user->id)
                ->orWhereIn('id', $assignedSectionIds))
            ->get(['id', 'school_id', 'academic_year_id', 'class_id', 'name', 'class_teacher_user_id'])
            ->sortBy([
                static fn (Section $first, Section $second): int => $first->schoolClass->sort_order <=> $second->schoolClass->sort_order,
                static fn (Section $first, Section $second): int => strnatcasecmp($first->schoolClass->name, $second->schoolClass->name),
                static fn (Section $first, Section $second): int => strnatcasecmp($first->name, $second->name),
            ])
            ->values();
    }
}
