<?php

namespace App\Livewire\Academics;

use App\Actions\Subjects\CreateStandardSubjects;
use App\Actions\Subjects\SaveSubject;
use App\Actions\Subjects\SetSubjectArchived;
use App\Enums\SubjectKind;
use App\Models\Subject;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Manage school subjects - scholastic and co-scholastic.
 *
 * @property-read Collection<int, Subject> $subjects
 * @property-read list<SubjectKind> $subjectKinds
 * @property-read bool $canCreate
 * @property-read bool $canActOnRows
 * @property-read bool $canManage
 */
#[Title('Subjects')]
class Subjects extends Component
{
    #[Locked]
    public ?string $editingId = null;

    public mixed $name = '';

    public mixed $code = '';

    public mixed $kind = SubjectKind::Scholastic->value;

    public bool $showFormModal = false;

    /**
     * Re-verify subject-view permission on mount and every subsequent Livewire hydration request.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Subject::class);
    }

    /**
     * Open the modal to create a new subject.
     */
    public function openCreateModal(): void
    {
        $this->authorize('create', Subject::class);

        $this->resetForm();
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit an existing subject in the current school.
     */
    public function openEditModal(mixed $subjectId): void
    {
        $subject = $this->findSchoolSubjectOrFail($subjectId);
        $this->authorize('update', $subject);

        $this->resetForm();
        $this->editingId = $subject->id;
        $this->name = $subject->name;
        $this->code = $subject->code ?? '';
        $this->kind = $subject->kind->value;
        $this->showFormModal = true;
    }

    /**
     * Validate and create or update a subject in the current school via SaveSubject.
     */
    public function save(SaveSubject $saveSubject): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $input = [
            'name' => $this->name,
            'code' => $this->code,
            'kind' => $this->kind,
        ];

        if ($this->editingId !== null) {
            try {
                $subject = $this->findSchoolSubjectOrFail($this->editingId);
            } catch (ModelNotFoundException) {
                $this->resetForm();
                $this->clearComputedCaches();
                Flux::toast(variant: 'danger', text: __('This subject no longer exists.'));

                return;
            }

            $this->authorize('update', $subject);

            try {
                $saveSubject->handle($actor, $input, $subject);
            } catch (ModelNotFoundException) {
                $this->resetForm();
                $this->clearComputedCaches();
                Flux::toast(variant: 'danger', text: __('This subject no longer exists.'));

                return;
            }

            Flux::toast(variant: 'success', text: __('Subject updated.'));
        } else {
            $this->authorize('create', Subject::class);

            $saveSubject->handle($actor, $input);

            Flux::toast(variant: 'success', text: __('Subject created.'));
        }

        $this->resetForm();
        $this->refreshAfterMutation();
    }

    /**
     * Add missing standard subjects for the current school.
     */
    public function createStandardSubjects(CreateStandardSubjects $createStandardSubjects): void
    {
        $this->authorize('create', Subject::class);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $created = $createStandardSubjects->handle($actor);

        $this->refreshAfterMutation();

        if ($created->isEmpty()) {
            Flux::toast(text: __('All standard subjects are already set up.'));

            return;
        }

        Flux::toast(variant: 'success', text: trans_choice(
            '{1} Added :count standard subject.|[2,*] Added :count standard subjects.',
            $created->count(),
            ['count' => $created->count()],
        ));
    }

    /**
     * Archive an active subject in the current school.
     */
    public function archive(mixed $subjectId, SetSubjectArchived $setSubjectArchived): void
    {
        $subject = $this->findSchoolSubjectOrFail($subjectId);
        $this->authorize('archive', $subject);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $setSubjectArchived->handle($actor, $subject, true);
        } catch (ModelNotFoundException) {
            $this->refreshAfterMutation();
            Flux::toast(variant: 'danger', text: __('This subject no longer exists.'));

            return;
        }

        $this->refreshAfterMutation();

        Flux::toast(variant: 'success', text: __('Subject archived.'));
    }

    /**
     * Restore a previously archived subject in the current school.
     */
    public function restore(mixed $subjectId, SetSubjectArchived $setSubjectArchived): void
    {
        $subject = $this->findSchoolSubjectOrFail($subjectId);
        $this->authorize('restore', $subject);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $setSubjectArchived->handle($actor, $subject, false);
        } catch (ModelNotFoundException) {
            $this->refreshAfterMutation();
            Flux::toast(variant: 'danger', text: __('This subject no longer exists.'));

            return;
        }

        $this->refreshAfterMutation();

        Flux::toast(variant: 'success', text: __('Subject restored.'));
    }

    /**
     * Cancel and reset the subject modal form state.
     */
    public function cancel(): void
    {
        $this->resetForm();
    }

    /**
     * Clear subject form inputs, editing target, and validation state.
     */
    public function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'code', 'kind']);
        $this->showFormModal = false;
        $this->resetValidation();
    }

    /**
     * Get all subjects for the current school ordered with scholastic subjects before co-scholastic.
     *
     * @return Collection<int, Subject>
     */
    #[Computed]
    public function subjects(): Collection
    {
        return Subject::query()
            ->ordered()
            ->get();
    }

    /**
     * Get all subject kind enum options.
     *
     * @return list<SubjectKind>
     */
    #[Computed]
    public function subjectKinds(): array
    {
        return SubjectKind::cases();
    }

    /**
     * Determine whether the current user can create subjects.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Subject::class) ?? false;
    }

    /**
     * Determine whether any subject row action is available to the current user.
     */
    #[Computed]
    public function canActOnRows(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($this->subjects as $subject) {
            $ability = $subject->isArchived() ? 'restore' : 'archive';

            if ($user->can('update', $subject) || $user->can($ability, $subject)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the current user can create subjects.
     */
    #[Computed]
    public function canManage(): bool
    {
        return $this->canCreate;
    }

    /**
     * Render the subjects setup page.
     */
    public function render(): View
    {
        return view('livewire.academics.subjects');
    }

    /**
     * Refresh caches after a subject mutation.
     */
    private function refreshAfterMutation(): void
    {
        $this->clearComputedCaches();
    }

    /**
     * Invalidate cached computed properties after state changes.
     */
    private function clearComputedCaches(): void
    {
        unset(
            $this->subjects,
            $this->canActOnRows,
        );
    }

    /**
     * Resolve a subject owned by the current school after verifying access and ULID format.
     */
    private function findSchoolSubjectOrFail(mixed $subjectId): Subject
    {
        $this->authorize('viewAny', Subject::class);

        if (! is_string($subjectId) || ! Str::isUlid($subjectId)) {
            abort(404);
        }

        return Subject::query()->findOrFail($subjectId);
    }
}
