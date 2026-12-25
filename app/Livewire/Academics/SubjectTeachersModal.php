<?php

namespace App\Livewire\Academics;

use App\Actions\TeachingAssignments\SaveSectionTeachers;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Subject;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Queries\TeacherCandidatesQuery;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Show or edit who teaches each subject to one section, embedded by the Subject teachers tab.
 *
 * Runs as its own component so opening and saving render only the modal, never the sections table. Managers get
 * a teacher picker per subject while the year is open; everyone else, or anyone viewing a closed year, gets a list.
 *
 * @property-read Collection<int, Subject> $subjects
 * @property-read Collection<int, Membership> $candidates
 * @property-read list<string> $candidateUserIds
 * @property-read array<string, string|null> $candidateRoleLabels
 */
class SubjectTeachersModal extends Component
{
    /**
     * Browser event that opens the modal for a section, with a `sectionId` parameter.
     */
    public const string OPEN_EVENT = 'open-subject-teachers';

    /**
     * Browser event dispatched when subject teachers changed, or a save found them changed elsewhere.
     */
    public const string CHANGED_EVENT = 'subject-teachers-changed';

    /** Server-locked ULID of the section shown in the modal. */
    #[Locked]
    public ?string $sectionId = null;

    /** Server-locked "Class - Section" label for the heading. */
    #[Locked]
    public ?string $sectionLabel = null;

    /** Server-locked academic year name for the subheading. */
    #[Locked]
    public ?string $academicYearName = null;

    /** Whether the modal only lists teachers, because the user cannot manage them or the year is closed. */
    #[Locked]
    public bool $isReadOnly = true;

    /** Server-locked optimistic-concurrency token for the section's subject teachers. */
    #[Locked]
    public ?string $version = null;

    /**
     * Saved teacher per subject ID, with names, so a teacher disabled since can still be shown.
     *
     * @var array<string, array{id: string, name: string}>
     */
    #[Locked]
    public array $savedTeachers = [];

    /**
     * Picked teacher user ID per subject ID, or an empty string for none.
     *
     * Typed mixed because the client can send any shape; the save action validates every entry.
     */
    public mixed $teachers = [];

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showModal = false;

    /**
     * Re-authorize access to subject teachers on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', TeachingAssignment::class);
    }

    /**
     * Clear the modal when it closes, or when a tampered client opens it without a section.
     */
    public function updatedShowModal(mixed $value): void
    {
        if ($value !== true || $this->sectionId === null) {
            $this->resetModal();
        }
    }

    /**
     * Open the modal for a section of the current school.
     */
    #[On(self::OPEN_EVENT)]
    public function open(mixed $sectionId): void
    {
        $section = $this->findSchoolSectionOrFail($sectionId);
        $user = auth()->user();

        $this->resetModal();

        $this->sectionId = $section->id;
        $this->sectionLabel = "{$section->schoolClass->name} - {$section->name}";
        $this->academicYearName = $section->academicYear->name;
        $this->isReadOnly = $section->academicYear->isClosed()
            || ! ($user instanceof User && $user->can('manageSection', [TeachingAssignment::class, $section]));
        $this->version = TeachingAssignment::versionTokenFor($section->teachingAssignments);

        $teachers = [];

        foreach ($section->teachingAssignments as $assignment) {
            $teachers[$assignment->subject_id] = $assignment->teacher_user_id;
            $this->savedTeachers[$assignment->subject_id] = [
                'id' => $assignment->teacher_user_id,
                'name' => $assignment->teacher->name ?? '',
            ];
        }

        foreach ($this->subjects as $subject) {
            $teachers[$subject->id] ??= '';
        }

        $this->teachers = $teachers;
        $this->showModal = true;
    }

    /**
     * Save the picked teachers through the action, which re-checks permission, the year, and every teacher.
     */
    public function save(SaveSectionTeachers $saveSectionTeachers): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->authorize('manageAny', TeachingAssignment::class);

        if ($this->isReadOnly || $this->sectionId === null) {
            $this->resetModal();

            return;
        }

        try {
            $section = $this->findSchoolSectionOrFail($this->sectionId);
            $saveSectionTeachers->handle($actor, $section, $this->teachers, $this->version);
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to change subject teachers.'));

            return;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This section no longer exists.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (array_key_exists('academic_year_id', $errors)) {
                $this->closeAfterConflict(__(SaveSectionTeachers::CLOSED_YEAR_MESSAGE));

                return;
            }

            if (array_key_exists('section', $errors)) {
                $this->closeAfterConflict(__(SaveSectionTeachers::STALE_VERSION_MESSAGE));

                return;
            }

            $this->setErrorBag($exception->validator->errors());

            return;
        }

        $this->resetModal();
        $this->dispatch(self::CHANGED_EVENT);
        Flux::toast(variant: 'success', text: __('Subject teachers saved.'));
    }

    /**
     * Get the subjects listed in the modal: every active subject, plus inactive ones that still have a teacher here.
     *
     * @return Collection<int, Subject>
     */
    #[Computed]
    public function subjects(): Collection
    {
        $assignedSubjectIds = array_keys($this->savedTeachers);

        return Subject::query()
            ->select(['id', 'school_id', 'name', 'kind', 'status'])
            ->where(static function ($query) use ($assignedSubjectIds): void {
                $query->active();

                if ($assignedSubjectIds !== []) {
                    $query->orWhereIn('id', $assignedSubjectIds);
                }
            })
            ->ordered()
            ->get();
    }

    /**
     * Get the staff who can be picked as a subject teacher, loaded only while the modal can edit.
     *
     * @return Collection<int, Membership>
     */
    #[Computed]
    public function candidates(): Collection
    {
        if ($this->isReadOnly) {
            return new Collection;
        }

        return app(TeacherCandidatesQuery::class)->forSchool(CurrentSchool::idOrFail());
    }

    /**
     * Get the user IDs of the pickable staff.
     *
     * @return list<string>
     */
    #[Computed]
    public function candidateUserIds(): array
    {
        return array_values($this->candidates->pluck('user_id')->all());
    }

    /**
     * Map pickable staff user IDs to their translated school role label.
     *
     * @return array<string, string|null>
     */
    #[Computed]
    public function candidateRoleLabels(): array
    {
        return app(TeacherCandidatesQuery::class)->roleLabels($this->candidates, CurrentSchool::idOrFail());
    }

    /**
     * Render the subject teachers modal.
     */
    public function render(): View
    {
        return view('livewire.academics.subject-teachers-modal');
    }

    /**
     * Clear the section, picks, and errors, and close the modal.
     */
    private function resetModal(): void
    {
        $this->reset(['sectionId', 'sectionLabel', 'academicYearName', 'isReadOnly', 'version', 'savedTeachers', 'teachers']);
        $this->resetValidation();
        unset($this->subjects, $this->candidates, $this->candidateUserIds, $this->candidateRoleLabels);
        $this->showModal = false;
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetModal();
        $this->dispatch(self::CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve a section belonging to the current school, with its subject teachers, or abort for tampered input.
     *
     * @throws ModelNotFoundException<Section>
     */
    private function findSchoolSectionOrFail(mixed $sectionId): Section
    {
        $trimmedId = is_string($sectionId) ? trim($sectionId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->with([
                'academicYear:id,school_id,name,closed_at',
                'schoolClass:id,school_id,name',
                'teachingAssignments' => static fn ($query) => $query
                    ->withoutGlobalScope(SchoolScope::class)
                    ->where('school_id', CurrentSchool::idOrFail())
                    ->with('teacher:id,name'),
            ])
            ->firstOrFail();
    }
}
