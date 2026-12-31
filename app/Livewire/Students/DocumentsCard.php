<?php

namespace App\Livewire\Students;

use App\Actions\Students\RecordStudentDocuments;
use App\Enums\AdmissionDocument;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Admission documents checklist on the student edit page, so the office can follow up pending ones such as the TC.
 *
 * @property-read Student $student
 * @property-read bool $canViewSensitive
 * @property-read list<AdmissionDocument> $expectedDocuments
 */
class DocumentsCard extends Component
{
    #[Locked]
    public string $studentId = '';

    /** AdmissionDocument values ticked as received. Not locked because it is bound with wire:model. */
    public mixed $received = [];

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
     * Bind the card to the student being edited and tick the documents already received.
     */
    public function mount(string $studentId): void
    {
        $this->studentId = $studentId;
        $this->authorize('update', $this->student);
        $this->fillReceived();
    }

    /**
     * Record the checklist: newly ticked documents are dated today, unticked ones become pending again.
     */
    public function save(RecordStudentDocuments $recordStudentDocuments): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $received = is_array($this->received) ? array_values($this->received) : [];

        try {
            $recordStudentDocuments->handle($actor, $this->student, $received);
        } catch (AuthorizationException) {
            Flux::toast(variant: 'danger', text: __('You no longer have permission to change this student.'));

            return;
        } catch (ValidationException $exception) {
            unset($this->student, $this->expectedDocuments);
            $this->fillReceived();
            Flux::toast(variant: 'danger', text: $exception->validator->errors()->first());

            return;
        }

        unset($this->student, $this->expectedDocuments);
        $this->fillReceived();
        Flux::toast(variant: 'success', text: __('Admission documents updated.'));
    }

    /**
     * Determine whether the signed-in user may see sensitive details, which decide whether the caste certificate is expected.
     */
    #[Computed]
    public function canViewSensitive(): bool
    {
        return auth()->user()?->can('viewSensitive', Student::class) ?? false;
    }

    /**
     * Load the student with the columns that decide which documents are expected.
     */
    #[Computed]
    public function student(): Student
    {
        $columns = ['id', 'school_id', 'name', 'previous_school', 'documents_received'];

        if ($this->canViewSensitive) {
            $columns = [...$columns, 'social_category'];
        }

        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->select($columns)
            ->findOrFail($this->studentId);
    }

    /**
     * Get the documents expected for this student.
     *
     * @return list<AdmissionDocument>
     */
    #[Computed]
    public function expectedDocuments(): array
    {
        return $this->student->expectedDocuments($this->canViewSensitive);
    }

    /**
     * Render the documents checklist.
     */
    public function render(): View
    {
        return view('livewire.students.documents-card');
    }

    /**
     * Tick the expected documents already recorded as received.
     */
    private function fillReceived(): void
    {
        $this->received = array_values(array_map(
            static fn (AdmissionDocument $document): string => $document->value,
            array_filter(
                $this->expectedDocuments,
                fn (AdmissionDocument $document): bool => $this->student->documentReceivedOn($document) !== null,
            ),
        ));
    }
}
