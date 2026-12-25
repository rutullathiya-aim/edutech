<?php

namespace App\Livewire\Exams;

use App\Actions\Exams\Data\MarksSheet;
use App\Actions\Exams\ResolveMarksSheet;
use App\Actions\Exams\SaveExamMarks;
use App\Enums\ExamsTab;
use App\Models\Activity;
use App\Models\Exam;
use App\Models\ExamPaper;
use App\Models\Section;
use App\Models\User;
use App\Support\ExamMarkCell;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Marks grid for one paper in one section: type marks, AB, or EX for each student and part, and save them together.
 *
 * Snapshot state holds only the three IDs, the typed cells, and the cells as loaded, never guardian or other sensitive data.
 *
 * @property-read Exam $exam
 * @property-read Section $section
 * @property-read ExamPaper $paper
 * @property-read MarksSheet $sheet
 * @property-read bool $canEnter
 * @property-read bool $canViewSetup
 * @property-read string $examsUrl
 * @property-read string|null $readOnlyNotice
 * @property-read array{name: string, time: string}|null $lastSaved
 */
class Marks extends Component
{
    /** Browser event carrying the cells as loaded, so the page resets its unsaved-change tracking. */
    public const string SHEET_LOADED_EVENT = 'exam-marks-sheet-loaded';

    #[Locked]
    public string $examId = '';

    #[Locked]
    public string $sectionId = '';

    #[Locked]
    public string $paperId = '';

    /**
     * Typed cells: enrollment ULID => paper part ULID => input.
     *
     * Typed mixed because the client can send any shape. Read it through normalizedEntries().
     */
    public mixed $entries = [];

    /**
     * Canonical cells as loaded from the database, sent with each save so only the cells changed here are written.
     *
     * @var array<string, array<string, string>>
     */
    #[Locked]
    public array $loadedCells = [];

    private bool $readOnlyNoticeLoaded = false;

    private ?string $resolvedReadOnlyNotice = null;

    private bool $lastSavedLoaded = false;

    /** @var array{name: string, time: string}|null */
    private ?array $resolvedLastSaved = null;

    /**
     * Re-verify that the user may still see this sheet on every Livewire request.
     */
    public function boot(): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->can('viewAny', Exam::class)) {
            abort(403);
        }

        if ($this->paperId !== '' && ! $actor->can('viewMarks', [$this->exam, $this->section, $this->paper])) {
            abort(403);
        }
    }

    /**
     * Validate the route parameters and load the sheet.
     *
     * Records outside the current school, records that do not fit together, and sheets the user may not see are all a
     * 404, so another teacher's sheet looks the same as a missing one.
     */
    public function mount(string $exam, string $section, string $paper): void
    {
        $actor = $this->actor();

        if (! Str::isUlid($exam) || ! Str::isUlid($section) || ! Str::isUlid($paper)) {
            abort(404);
        }

        $this->examId = $exam;
        $this->sectionId = $section;
        $this->paperId = $paper;

        if (! $actor->can('viewMarks', [$this->exam, $this->section, $this->paper])) {
            abort(404);
        }

        $this->fillFromSheet();
    }

    /**
     * Normalize client-sent cells so a tampered payload cannot break rendering.
     */
    public function updatedEntries(): void
    {
        $this->entries = $this->normalizedEntries();
    }

    /**
     * Save the cells changed on this page.
     */
    public function save(SaveExamMarks $saveExamMarks): void
    {
        $actor = $this->actor();

        $this->resetValidation();

        try {
            $changedCount = $saveExamMarks->handle(
                $actor,
                $this->exam,
                $this->section,
                $this->paper,
                $this->normalizedEntries(),
                $this->loadedCells,
            );
        } catch (AuthorizationException) {
            $this->showSavedSheet();
            Flux::toast(variant: 'danger', text: __('You can no longer change these marks. Your changes were not saved.'));

            return;
        } catch (ModelNotFoundException) {
            Flux::toast(variant: 'danger', text: __('This paper or section no longer exists.'));
            $this->redirect($this->examsUrl, navigate: true);

            return;
        } catch (ValidationException $exception) {
            $this->showSaveErrors($exception);

            return;
        }

        $this->showSavedSheet();

        Flux::toast(
            variant: 'success',
            text: $changedCount === 0
                ? __('There were no changes to save.')
                : trans_choice('{1} :count mark saved.|[2,*] :count marks saved.', $changedCount, ['count' => $changedCount]),
        );
    }

    /**
     * Reload the saved marks, discarding unsaved changes.
     */
    public function reloadSheet(): void
    {
        $this->resetValidation();
        $this->showSavedSheet();
    }

    /**
     * Load the exam with its academic year.
     */
    #[Computed]
    public function exam(): Exam
    {
        return Exam::query()
            ->with('academicYear:id,school_id,name,starts_on,ends_on,closed_at')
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
     * Load the paper with its subject, exam class, and parts.
     */
    #[Computed]
    public function paper(): ExamPaper
    {
        return ExamPaper::query()
            ->with(['subject:id,school_id,name', 'examClass:id,school_id,exam_id,class_id', 'components'])
            ->whereKey($this->paperId)
            ->firstOrFail();
    }

    /**
     * Resolve the students on the sheet with their saved marks.
     */
    #[Computed]
    public function sheet(): MarksSheet
    {
        return app(ResolveMarksSheet::class)->handle($this->section, $this->paper);
    }

    /**
     * Determine whether the user may change these marks right now.
     */
    #[Computed]
    public function canEnter(): bool
    {
        return auth()->user()?->can('enterMarks', [$this->exam, $this->section, $this->paper]) ?? false;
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
     * Get the Exams page the breadcrumbs lead back to: the exams list, or the marks entry tab for users who only enter marks.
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
     * Explain why the marks are read-only, or null when the user may change them.
     */
    #[Computed]
    public function readOnlyNotice(): ?string
    {
        if (! $this->readOnlyNoticeLoaded) {
            $this->resolvedReadOnlyNotice = $this->computeReadOnlyNotice();
            $this->readOnlyNoticeLoaded = true;
        }

        return $this->resolvedReadOnlyNotice;
    }

    /**
     * Get who saved these marks last and when, or null when nobody has.
     *
     * @return array{name: string, time: string}|null
     */
    #[Computed]
    public function lastSaved(): ?array
    {
        if (! $this->lastSavedLoaded) {
            $this->resolvedLastSaved = $this->findLastSaved();
            $this->lastSavedLoaded = true;
        }

        return $this->resolvedLastSaved;
    }

    /**
     * Render the marks grid.
     */
    public function render(): View
    {
        return view('livewire.exams.marks')->title(__(':subject marks', ['subject' => $this->paper->subject->name]));
    }

    /**
     * Show a failed save. After a conflict, keep every cell typed here and take everyone else's saved marks.
     */
    private function showSaveErrors(ValidationException $exception): void
    {
        $errors = $exception->validator->errors();

        if ($errors->has('version')) {
            $this->rebaseOnSavedSheet();
        } elseif ($errors->has('marks')) {
            $this->showSavedSheet();
        }

        $this->setErrorBag($errors);

        $message = $errors->first('version') ?: $errors->first('marks');

        Flux::toast(
            variant: 'danger',
            text: $message !== '' ? $message : __('Some marks need fixing. Check the highlighted boxes.'),
        );
    }

    /**
     * Re-read the saved sheet after a conflict: cells changed here keep their typed value, the rest take the saved one.
     */
    private function rebaseOnSavedSheet(): void
    {
        $typedEntries = $this->normalizedEntries();
        $previouslyLoaded = $this->loadedCells;

        $this->clearComputedCaches();
        $savedCells = $this->sheet->cells();
        $entries = [];

        foreach ($savedCells as $enrollmentId => $cells) {
            foreach ($cells as $componentId => $savedCell) {
                $typed = $typedEntries[$enrollmentId][$componentId] ?? null;
                $loaded = $previouslyLoaded[$enrollmentId][$componentId] ?? ExamMarkCell::BLANK;
                $changedHere = $typed !== null && ExamMarkCell::normalize($typed) !== $loaded;

                $entries[$enrollmentId][$componentId] = $changedHere ? $typed : $savedCell;
            }
        }

        $this->entries = $entries;
        $this->loadedCells = $savedCells;

        $this->dispatch(self::SHEET_LOADED_EVENT, loadedCells: $savedCells);
    }

    /**
     * Re-read the saved sheet and tell the page it is the new baseline for unsaved changes.
     */
    private function showSavedSheet(): void
    {
        $this->clearComputedCaches();
        $this->fillFromSheet();

        $this->dispatch(self::SHEET_LOADED_EVENT, loadedCells: $this->loadedCells);
    }

    /**
     * Fill the typed and loaded cells from the saved sheet.
     */
    private function fillFromSheet(): void
    {
        $cells = $this->sheet->cells();

        $this->loadedCells = $cells;
        $this->entries = $cells;
    }

    /**
     * Keep only string cells under string enrollment and part keys, capped so oversized input stays invalid but small.
     *
     * @return array<string, array<string, string>>
     */
    private function normalizedEntries(): array
    {
        if (! is_array($this->entries)) {
            return [];
        }

        $entries = [];

        foreach ($this->entries as $enrollmentId => $cells) {
            if (! is_string($enrollmentId) || ! is_array($cells)) {
                continue;
            }

            foreach ($cells as $componentId => $value) {
                if (is_string($componentId) && is_string($value)) {
                    $entries[$enrollmentId][$componentId] = mb_substr($value, 0, ExamMarkCell::MAX_INPUT_LENGTH + 1);
                }
            }
        }

        return $entries;
    }

    /**
     * Compute the read-only explanation shown when the user cannot change the marks.
     */
    private function computeReadOnlyNotice(): ?string
    {
        if ($this->canEnter) {
            return null;
        }

        if ($this->exam->academicYear->isClosed()) {
            return __('This academic year is closed. Its marks are read-only.');
        }

        if ($this->exam->isLocked()) {
            return __('This exam is locked. Its marks are final and read-only.');
        }

        return __('Read-only view. You can see these marks but not change them.');
    }

    /**
     * Find the latest save of these marks in the activity log.
     *
     * @return array{name: string, time: string}|null
     */
    private function findLastSaved(): ?array
    {
        $activity = Activity::query()
            ->where('school_id', CurrentSchool::idOrFail())
            ->where('log_name', 'exam')
            ->where('event', 'exam_marks_saved')
            ->where('subject_type', (new ExamPaper)->getMorphClass())
            ->where('subject_id', $this->paperId)
            ->where('properties->section_id', $this->sectionId)
            ->latest()
            ->orderByDesc('id')
            ->first(['id', 'causer_id', 'created_at']);

        if (! $activity instanceof Activity) {
            return null;
        }

        $causerName = $activity->causer_id !== null
            ? User::query()->whereKey($activity->causer_id)->value('name')
            : null;

        return [
            'name' => is_string($causerName) ? $causerName : __('Former staff member'),
            'time' => $activity->created_at?->format('d/m/Y, g:i A') ?? '',
        ];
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

    /**
     * Forget cached computed state before reading the sheet again.
     */
    private function clearComputedCaches(): void
    {
        $this->readOnlyNoticeLoaded = false;
        $this->resolvedReadOnlyNotice = null;
        $this->lastSavedLoaded = false;
        $this->resolvedLastSaved = null;

        unset(
            $this->exam,
            $this->section,
            $this->paper,
            $this->sheet,
            $this->canEnter,
            $this->readOnlyNotice,
            $this->lastSaved,
        );
    }
}
