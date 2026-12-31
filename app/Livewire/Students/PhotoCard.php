<?php

namespace App\Livewire\Students;

use App\Actions\Students\UpdateStudentPhoto;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Photo card on the student edit page: upload, replace or remove the photo used on ID cards and registers.
 *
 * @property-read Student $student
 */
class PhotoCard extends Component
{
    use WithFileUploads;

    #[Locked]
    public string $studentId = '';

    /** The chosen photo upload. Not locked because it is bound with wire:model. */
    public mixed $photo = null;

    /**
     * Re-authorize student editing on every Livewire request once bound.
     */
    public function boot(): void
    {
        if ($this->studentId !== '') {
            $this->authorize('update', $this->student);
        }
    }

    /**
     * Bind the card to the student being edited.
     */
    public function mount(string $studentId): void
    {
        $this->studentId = $studentId;
        $this->authorize('update', $this->student);
    }

    /**
     * Save the chosen photo, replacing any earlier one.
     */
    public function save(UpdateStudentPhoto $updateStudentPhoto): void
    {
        if (! $this->photo instanceof TemporaryUploadedFile) {
            $this->addError('photo', __('Choose a photo to upload.'));

            return;
        }

        $this->persist($updateStudentPhoto, $this->photo, __('Photo saved.'));
    }

    /**
     * Remove the student's photo.
     */
    public function remove(UpdateStudentPhoto $updateStudentPhoto): void
    {
        $this->persist($updateStudentPhoto, null, __('Photo removed.'));
    }

    /**
     * Load the student with only the columns the photo card needs.
     */
    #[Computed]
    public function student(): Student
    {
        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->select(['id', 'school_id', 'name', 'photo_path'])
            ->findOrFail($this->studentId);
    }

    /**
     * Render the photo card.
     */
    public function render(): View
    {
        return view('livewire.students.photo-card');
    }

    /**
     * Run the photo action and report the outcome.
     */
    private function persist(UpdateStudentPhoto $updateStudentPhoto, ?UploadedFile $photo, string $successMessage): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->resetValidation();

        try {
            $updateStudentPhoto->handle($actor, $this->student, $photo);
        } catch (AuthorizationException) {
            Flux::toast(variant: 'danger', text: __('You no longer have permission to change this student.'));

            return;
        } catch (ValidationException $exception) {
            $this->addError('photo', $exception->validator->errors()->first());

            return;
        }

        $this->photo = null;
        unset($this->student);
        Flux::toast(variant: 'success', text: $successMessage);
    }
}
