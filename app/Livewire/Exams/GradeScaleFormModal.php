<?php

namespace App\Livewire\Exams;

use App\Actions\GradeScales\CreateGradeScale;
use App\Actions\GradeScales\UpdateGradeScale;
use App\Models\GradeScale;
use App\Models\GradeScaleBand;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Support\CompactDecimal;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Add and edit modal for grade scales, embedded by the Grade scales tab.
 *
 * The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads its data on CHANGED_EVENT.
 *
 * @property-read bool $canCreate
 * @property-read bool $canAddBand
 * @property-read bool $canRemoveBand
 */
class GradeScaleFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a scale.
     */
    public const string OPEN_CREATE_EVENT = 'open-grade-scale-create';

    /**
     * Browser event that opens the modal to edit a scale, with a `scaleId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-grade-scale-edit';

    /**
     * Browser event dispatched when scale data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string CHANGED_EVENT = 'grade-scales-changed';

    /**
     * Rows a new scale starts with; the last one starts at 0%.
     */
    private const int NEW_SCALE_ROWS = 3;

    /** Server-locked ULID of the scale being edited, or null when adding. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    /** Whether a final exam uses the edited scale, so only its name may change. */
    #[Locked]
    public bool $gradesFrozen = false;

    public mixed $name = '';

    /**
     * The grade rows being edited, highest first, each with a `grade` and a `min_percent`; the actions validate them.
     */
    public mixed $bands = [];

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize grade scale access on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', GradeScale::class);
    }

    /**
     * Clear the form when the modal closes, or block a tampered client open that has no authorized target.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || ($this->editingId === null && ! $this->canCreate)) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add a scale.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(): void
    {
        abort_unless($this->canCreate, 403);

        $this->resetForm();

        $rows = [];

        for ($row = 1; $row <= self::NEW_SCALE_ROWS; $row++) {
            $rows[] = ['grade' => '', 'min_percent' => $row === self::NEW_SCALE_ROWS ? '0' : ''];
        }

        $this->bands = $rows;
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a scale in the current school, checking manageAny (403) before the ID (404).
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $scaleId): void
    {
        $this->authorize('manageAny', GradeScale::class);

        $scale = $this->findSchoolScaleOrFail($scaleId);

        $this->authorize('update', $scale);

        $this->resetForm();

        $this->editingId = $scale->id;
        $this->editingVersion = $scale->versionToken();
        $this->gradesFrozen = $scale->isUsedByFinalExam();
        $this->name = $scale->name;
        $this->bands = $scale->bands
            ->map(static fn (GradeScaleBand $band): array => [
                'grade' => $band->grade,
                'min_percent' => CompactDecimal::format($band->min_percent),
            ])
            ->values()
            ->all();
        $this->showFormModal = true;
    }

    /**
     * Add an empty grade row above the lowest grade.
     */
    public function addBand(): void
    {
        if ($this->gradesFrozen || ! $this->canAddBand) {
            return;
        }

        $rows = $this->bandRows();
        array_splice($rows, max(count($rows) - 1, 0), 0, [['grade' => '', 'min_percent' => '']]);

        $this->bands = $rows;
        $this->resetValidation();
    }

    /**
     * Remove a grade row.
     */
    public function removeBand(mixed $index): void
    {
        $rows = $this->bandRows();

        if ($this->gradesFrozen || ! $this->canRemoveBand || ! is_int($index) || ! array_key_exists($index, $rows)) {
            return;
        }

        array_splice($rows, $index, 1);

        $this->bands = $rows;
        $this->resetValidation();
    }

    /**
     * Create or update the scale through the action, which re-checks permission and every grade.
     */
    public function save(CreateGradeScale $createGradeScale, UpdateGradeScale $updateGradeScale): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->resetValidation();

        $saved = $this->editingId === null
            ? $this->createScale($actor, $createGradeScale)
            : $this->updateScale($actor, $updateGradeScale);

        if ($saved) {
            $this->resetForm();
            $this->dispatch(self::CHANGED_EVENT);
        }
    }

    /**
     * Determine whether the authenticated user may add scales.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', GradeScale::class) ?? false;
    }

    /**
     * Determine whether another grade row fits on the scale.
     */
    #[Computed]
    public function canAddBand(): bool
    {
        return count($this->bandRows()) < GradeScale::MAX_BANDS;
    }

    /**
     * Determine whether a grade row may be removed without going below the minimum.
     */
    #[Computed]
    public function canRemoveBand(): bool
    {
        return count($this->bandRows()) > GradeScale::MIN_BANDS;
    }

    /**
     * Render the grade scale modal.
     */
    public function render(): View
    {
        return view('livewire.exams.grade-scale-form-modal');
    }

    /**
     * Save a new scale for the current school.
     */
    private function createScale(User $actor, CreateGradeScale $createGradeScale): bool
    {
        abort_unless($this->canCreate, 403);

        try {
            $createGradeScale->handle($actor, [
                'name' => $this->name,
                'bands' => $this->bands,
            ]);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add grade scales.'));

            return false;
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return false;
        }

        Flux::toast(variant: 'success', text: __('Grade scale added.'));

        return true;
    }

    /**
     * Save changes to the locked scale target.
     */
    private function updateScale(User $actor, UpdateGradeScale $updateGradeScale): bool
    {
        try {
            $scale = $this->findSchoolScaleOrFail($this->editingId);

            $updateGradeScale->handle($actor, $scale, [
                'name' => $this->name,
                'bands' => $this->bands,
                'expected_version' => $this->editingVersion,
            ]);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this grade scale.'));

            return false;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This grade scale no longer exists.'));

            return false;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (array_key_exists('scale', $errors)) {
                $message = $errors['scale'][0] ?? null;
                $this->closeAfterConflict(is_string($message) ? $message : __('This grade scale was changed in another session.'));

                return false;
            }

            $this->setErrorBag($exception->validator->errors());

            return false;
        }

        Flux::toast(variant: 'success', text: __('Grade scale saved.'));

        return true;
    }

    /**
     * Clear the form, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset(['editingId', 'editingVersion', 'gradesFrozen', 'name', 'bands']);
        $this->resetValidation();
        $this->showFormModal = false;

        unset($this->canAddBand, $this->canRemoveBand);
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Get the grade rows as a clean list, dropping anything a tampered client sent that is not a row.
     *
     * @return list<array{grade: string, min_percent: string}>
     */
    private function bandRows(): array
    {
        if (! is_array($this->bands)) {
            return [];
        }

        $rows = [];

        foreach ($this->bands as $band) {
            if (! is_array($band)) {
                continue;
            }

            $grade = $band['grade'] ?? '';
            $minPercent = $band['min_percent'] ?? '';

            $rows[] = [
                'grade' => is_string($grade) ? $grade : '',
                'min_percent' => is_string($minPercent) || is_int($minPercent) || is_float($minPercent) ? (string) $minPercent : '',
            ];
        }

        return $rows;
    }

    /**
     * Resolve a grade scale from the current school, with its grades, or abort cleanly for tampered input.
     *
     * @throws ModelNotFoundException<GradeScale>
     */
    private function findSchoolScaleOrFail(mixed $scaleId): GradeScale
    {
        $trimmedId = is_string($scaleId) ? trim($scaleId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return GradeScale::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->with('bands')
            ->firstOrFail();
    }
}
