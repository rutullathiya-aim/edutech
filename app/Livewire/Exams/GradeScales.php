<?php

namespace App\Livewire\Exams;

use App\Actions\GradeScales\AddStandardGradeScale;
use App\Actions\GradeScales\DeleteGradeScale;
use App\Actions\GradeScales\MakeGradeScaleDefault;
use App\Models\GradeScale;
use App\Models\Scopes\SchoolScope;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * List the school's grade scales, make one the default, add the standard CBSE scale, and delete unused scales.
 *
 * Adding and editing happen in the embedded GradeScaleFormModal.
 *
 * @property-read Collection<int, GradeScale> $scales
 * @property-read bool $canCreate
 * @property-read bool $canManage
 * @property-read bool $hasStandardScale
 */
class GradeScales extends Component
{
    /** Server-locked ULID of the scale targeted for deletion. */
    #[Locked]
    public ?string $deletingId = null;

    /** Server-locked name of the scale targeted for deletion. */
    #[Locked]
    public ?string $deletingName = null;

    /** Server-locked optimistic-concurrency token checked on delete. */
    #[Locked]
    public ?string $deletingVersion = null;

    /** Whether the delete confirmation modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showDeleteModal = false;

    /**
     * Re-verify grade scale access on mount and every subsequent Livewire request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', GradeScale::class);
    }

    /**
     * Re-read the scales after the form modal saved, or found the edited scale changed elsewhere.
     */
    #[On(GradeScaleFormModal::CHANGED_EVENT)]
    public function refreshScales(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Clear delete confirmation state when the modal closes, or block unauthorized client opens.
     */
    public function updatedShowDeleteModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManage || $this->deletingId === null) {
            $this->resetDeleteModal();
        }
    }

    /**
     * Add the standard CBSE scale, which becomes the default when the school has none.
     */
    public function addStandardScale(AddStandardGradeScale $addStandardGradeScale): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('create', GradeScale::class);

        try {
            $addStandardGradeScale->handle($actor);
        } catch (ValidationException $exception) {
            $this->clearComputedCaches();
            $this->toastFirstError($exception, __('Unable to add the CBSE scale.'));

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('CBSE grade scale added.'));
    }

    /**
     * Make a scale the default for new exam classes.
     */
    public function makeDefault(mixed $scaleId, MakeGradeScaleDefault $makeGradeScaleDefault): void
    {
        $actor = $this->actorOrFail();

        // Enforce manageAny (403) before validating ID format or running the scoped lookup (404).
        $this->authorize('manageAny', GradeScale::class);

        try {
            $scale = $this->findSchoolScaleOrFail($scaleId);
            $this->authorize('update', $scale);

            $updatedScale = $makeGradeScaleDefault->handle($actor, $scale);
        } catch (ModelNotFoundException) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: __('This grade scale no longer exists.'));

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __(':name is now the default scale.', ['name' => $updatedScale->name]));
    }

    /**
     * Open the confirmation modal before deleting a scale that is neither the default nor in use.
     */
    public function confirmDelete(mixed $scaleId): void
    {
        // Enforce manageAny (403) before validating ID format or running the scoped lookup (404).
        $this->authorize('manageAny', GradeScale::class);

        $scale = $this->findSchoolScaleOrFail($scaleId);
        $this->authorize('delete', $scale);

        if ($scale->is_default || $scale->examClasses()->exists()) {
            $this->clearComputedCaches();
            Flux::toast(variant: 'danger', text: $scale->is_default
                ? __('The default scale cannot be deleted. Make another scale the default first.')
                : __('This scale is used by an exam, so it cannot be deleted.'));

            return;
        }

        $this->deletingId = $scale->id;
        $this->deletingName = $scale->name;
        $this->deletingVersion = $scale->load('bands')->versionToken();
        $this->showDeleteModal = true;
    }

    /**
     * Delete the scale targeted by the confirmation modal.
     */
    public function delete(DeleteGradeScale $deleteGradeScale): void
    {
        $actor = $this->actorOrFail();

        $this->authorize('manageAny', GradeScale::class);

        if ($this->deletingId === null) {
            $this->resetDeleteModal();

            return;
        }

        try {
            $scale = $this->findSchoolScaleOrFail($this->deletingId);
            $deleteGradeScale->handle($actor, $scale, $this->deletingVersion);
        } catch (AuthorizationException) {
            $this->finishDelete();
            Flux::toast(variant: 'danger', text: __('You no longer have permission to delete grade scales.'));

            return;
        } catch (ModelNotFoundException) {
            $this->finishDelete();
            Flux::toast(variant: 'danger', text: __('This grade scale no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $this->finishDelete();
            $this->toastFirstError($exception, __('Unable to delete the grade scale.'));

            return;
        }

        $this->finishDelete();
        Flux::toast(variant: 'success', text: __('Grade scale deleted.'));
    }

    /**
     * Load the school's scales with their grades and how many exams use each, default first.
     *
     * @return Collection<int, GradeScale>
     */
    #[Computed]
    public function scales(): Collection
    {
        return GradeScale::query()
            ->ordered()
            ->with('bands')
            ->withCount(['examClasses as exams_count' => static function ($query): void {
                $query->select(DB::raw('count(distinct exam_id)'));
            }])
            ->get();
    }

    /**
     * Determine whether the current user can add scales.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', GradeScale::class) ?? false;
    }

    /**
     * Determine whether the current user may manage scales, which decides whether actions and modals are shown.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('manageAny', GradeScale::class) ?? false;
    }

    /**
     * Determine whether the school already has a scale with the standard name.
     */
    #[Computed]
    public function hasStandardScale(): bool
    {
        return $this->scales->contains(static fn (GradeScale $scale): bool => $scale->name === GradeScale::STANDARD_NAME);
    }

    /**
     * Render the grade scales tab panel.
     */
    public function render(): View
    {
        return view('livewire.exams.grade-scales');
    }

    /**
     * Invalidate all cached computed properties after a scale changed.
     */
    private function clearComputedCaches(): void
    {
        unset($this->scales, $this->canCreate, $this->canManage, $this->hasStandardScale);
    }

    /**
     * Close the delete confirmation and re-read the scales.
     */
    private function finishDelete(): void
    {
        $this->resetDeleteModal();
        $this->clearComputedCaches();
    }

    /**
     * Clear pending delete confirmation state.
     */
    private function resetDeleteModal(): void
    {
        $this->reset(['deletingId', 'deletingName', 'deletingVersion']);
        $this->showDeleteModal = false;
    }

    /**
     * Show the first validation message of a failed action as an error toast.
     */
    private function toastFirstError(ValidationException $exception, string $fallback): void
    {
        $message = collect($exception->errors())->flatten()->first();

        Flux::toast(variant: 'danger', text: is_string($message) ? $message : $fallback);
    }

    /**
     * Get the signed-in user or abort.
     */
    private function actorOrFail(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }

    /**
     * Resolve a grade scale belonging to the current school or abort cleanly for tampered input.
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
            ->firstOrFail();
    }
}
