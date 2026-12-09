<?php

namespace App\Livewire\Setup;

use App\Actions\Subjects\SyncClassSubjects;
use App\Concerns\ClassSubjectValidationRules;
use App\Enums\AcademicSetupTab;
use App\Models\ClassSubject;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use LogicException;

/**
 * Manage class curriculum - assign subjects to each class and configure optional status and report order.
 *
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Collection<int, Subject> $activeSubjects
 * @property-read SchoolClass|null $selectedClass
 * @property-read bool $canManageCurriculum
 */
#[Title('Curriculum')]
class Curriculum extends Component
{
    use ClassSubjectValidationRules;

    public string $selectedClassId = '';

    /**
     * Per-subject curriculum checklist state keyed by subject ULID.
     *
     * @var array<string, array{enabled: bool, is_optional: bool, sort_order: int|string}>
     */
    public array $curriculumRows = [];

    private bool $selectedClassLoaded = false;

    private ?SchoolClass $resolvedSelectedClass = null;

    /**
     * Re-verify subject-view permission on mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Subject::class);
    }

    /**
     * Initialize the curriculum class selection to the first active class.
     */
    public function mount(): void
    {
        $firstClass = $this->activeClasses->first();

        $this->selectedClassId = $firstClass instanceof SchoolClass ? $firstClass->id : '';
    }

    /**
     * Reload the checklist rows when switching the selected class.
     */
    public function updatedSelectedClassId(): void
    {
        $this->resetValidation();
        $this->clearComputedCaches();
        $this->loadCurriculumRows();
    }

    /**
     * Refresh curriculum rows when the AcademicSetup shell switches to the Curriculum tab.
     */
    #[On('academic-tab-changed')]
    public function onAcademicTabChanged(string $tab): void
    {
        if ($tab === AcademicSetupTab::Curriculum->value) {
            $this->loadCurriculumRows();
        }
    }

    /**
     * Replace the selected class's subject curriculum atomically.
     */
    public function saveCurriculum(SyncClassSubjects $syncClassSubjects): void
    {
        $this->authorize('manageCurriculum', Subject::class);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->selectedClassId = trim($this->selectedClassId);

        $items = [];

        foreach ($this->curriculumRows as $subjectId => $row) {
            if (empty($row['enabled'])) {
                continue;
            }

            $rawOrder = $row['sort_order'];

            $items[] = [
                'subject_id' => (string) $subjectId,
                'is_optional' => (bool) $row['is_optional'],
                'sort_order' => is_string($rawOrder) ? trim($rawOrder) : $rawOrder,
            ];
        }

        /** @var array{class_id: string, items: list<array{subject_id: string, is_optional: bool, sort_order: int|string}>} $validated */
        $validated = Validator::make(
            [
                'class_id' => $this->selectedClassId,
                'items' => $items,
            ],
            $this->classSubjectSyncRules(),
        )->validate();

        $schoolClass = SchoolClass::query()->findOrFail($validated['class_id']);

        $normalizedItems = array_map(
            static fn (array $item): array => [
                'subject_id' => $item['subject_id'],
                'is_optional' => (bool) $item['is_optional'],
                'sort_order' => (int) $item['sort_order'],
            ],
            $validated['items'],
        );

        try {
            $syncClassSubjects->handle($schoolClass, $normalizedItems, $actor);
        } catch (LogicException $exception) {
            $this->clearComputedCaches();
            $this->loadCurriculumRows();
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }

        $this->resetValidation();
        $this->clearComputedCaches();
        $this->loadCurriculumRows();

        Flux::toast(variant: 'success', text: __('Class curriculum saved.'));
    }

    /**
     * Render the curriculum setup page.
     */
    public function render(): View
    {
        return view('livewire.setup.curriculum');
    }

    /**
     * Get all active classes ordered by sort_order for curriculum selection.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function activeClasses(): Collection
    {
        return SchoolClass::query()
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Get all active (unarchived) subjects ordered by kind and name.
     *
     * @return Collection<int, Subject>
     */
    #[Computed]
    public function activeSubjects(): Collection
    {
        return Subject::query()
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Get the currently selected active class within the current school, memoizing null safely.
     */
    #[Computed]
    public function selectedClass(): ?SchoolClass
    {
        if (! $this->selectedClassLoaded) {
            $this->resolvedSelectedClass = $this->selectedClassId !== '' && Str::isUlid($this->selectedClassId)
                ? $this->activeClasses->firstWhere('id', $this->selectedClassId)
                : null;
            $this->selectedClassLoaded = true;
        }

        return $this->resolvedSelectedClass;
    }

    /**
     * Determine whether the current user can sync class subject curriculum.
     */
    #[Computed]
    public function canManageCurriculum(): bool
    {
        return auth()->user()?->can('manageCurriculum', Subject::class) ?? false;
    }

    /**
     * Synchronize the checklist rows from active subjects and existing class assignments.
     */
    private function loadCurriculumRows(): void
    {
        $schoolClass = $this->selectedClass;
        $activeSubjects = $this->activeSubjects;

        $existing = $schoolClass instanceof SchoolClass
            ? ClassSubject::query()
                ->where('class_id', $schoolClass->id)
                ->get()
                ->keyBy('subject_id')
            : new Collection;

        $rows = [];
        $orderCounter = 1;

        foreach ($activeSubjects as $subject) {
            /** @var ClassSubject|null $assigned */
            $assigned = $existing->get($subject->id);

            $rows[$subject->id] = [
                'enabled' => $assigned instanceof ClassSubject,
                'is_optional' => $assigned instanceof ClassSubject ? $assigned->is_optional : false,
                'sort_order' => $assigned instanceof ClassSubject ? $assigned->sort_order : $orderCounter,
            ];

            $orderCounter++;
        }

        $this->curriculumRows = $rows;
    }

    /**
     * Invalidate cached computed properties after state changes.
     */
    private function clearComputedCaches(): void
    {
        $this->selectedClassLoaded = false;
        $this->resolvedSelectedClass = null;

        unset(
            $this->activeSubjects,
            $this->activeClasses,
            $this->selectedClass,
            $this->canManageCurriculum,
        );
    }
}
