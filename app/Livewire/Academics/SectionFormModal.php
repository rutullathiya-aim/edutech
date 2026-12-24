<?php

namespace App\Livewire\Academics;

use App\Actions\Sections\CreateSection;
use App\Actions\Sections\UpdateSection;
use App\Enums\SchoolRole;
use App\Livewire\Forms\SectionForm;
use App\Models\AcademicYear;
use App\Models\Membership;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\User;
use App\Support\TenantPermissions;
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
 * Create and edit modal for class sections, embedded by the Sections tab.
 *
 * Runs as its own component so opening the modal, failed validation, and saving render only the modal,
 * never the sections table, and the class and class-teacher lists load only while the modal is open.
 * The tab opens it with OPEN_CREATE_EVENT and OPEN_EDIT_EVENT and re-reads its data on SECTIONS_CHANGED_EVENT.
 *
 * @property-read bool $canCreate
 * @property-read bool $canAssignClassTeacher
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Collection<int, Membership> $activeClassTeacherCandidates
 * @property-read list<string> $activeClassTeacherUserIds
 * @property-read array<string, string|null> $activeClassTeacherRoleLabels
 */
class SectionFormModal extends Component
{
    /**
     * Browser event that opens the modal to add a section, with an `academicYearId` parameter.
     */
    public const string OPEN_CREATE_EVENT = 'open-section-create';

    /**
     * Browser event that opens the modal to edit a section, with a `sectionId` parameter.
     */
    public const string OPEN_EDIT_EVENT = 'open-section-edit';

    /**
     * Browser event dispatched when section data changed, or a save found it changed elsewhere, so the tab re-reads it.
     */
    public const string SECTIONS_CHANGED_EVENT = 'sections-changed';

    /** Server-locked ULID of the section being edited, or null when creating. */
    #[Locked]
    public ?string $editingId = null;

    /** Server-locked ULID of the academic year the section belongs to. */
    #[Locked]
    public ?string $academicYearId = null;

    /** Server-locked academic year name shown in the modal subheading. */
    #[Locked]
    public ?string $academicYearName = null;

    /** Whether class and section name are locked because enrollments or attendance sessions already exist. */
    #[Locked]
    public bool $isIdentityLocked = false;

    /** Server-locked original class ULID used to recover locked edits safely. */
    #[Locked]
    public ?string $editingOriginalClassId = null;

    /** Server-locked original class display name used when the class was later marked inactive. */
    #[Locked]
    public ?string $editingOriginalClassName = null;

    /** Server-locked original section name used to recover locked edits safely. */
    #[Locked]
    public ?string $editingOriginalName = null;

    /** Server-locked original class teacher ULID used to display disabled teachers safely on edit. */
    #[Locked]
    public ?string $editingOriginalClassTeacherId = null;

    /** Server-locked original class teacher display name used when the staff member was later disabled. */
    #[Locked]
    public ?string $editingOriginalClassTeacherName = null;

    /** Server-locked optimistic-concurrency token checked on update. */
    #[Locked]
    public ?string $editingVersion = null;

    public SectionForm $form;

    /** Whether the modal is visible. Not locked because it is bound with wire:model on <flux:modal>. */
    public bool $showFormModal = false;

    /**
     * Re-authorize section access on every Livewire request, like the host tab.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Section::class);
    }

    /**
     * Clear the form when the modal closes, or block a tampered client open that has no authorized target.
     */
    public function updatedShowFormModal(mixed $value): void
    {
        if ($value !== true || $this->academicYearId === null || ($this->editingId === null && ! $this->canCreate)) {
            $this->resetForm();
        }
    }

    /**
     * Open the modal to add a section to an open academic year of the current school.
     */
    #[On(self::OPEN_CREATE_EVENT)]
    public function openCreateModal(mixed $academicYearId): void
    {
        abort_unless($this->canCreate, 403);

        $academicYear = $this->findSchoolAcademicYearOrFail($academicYearId);

        if ($academicYear->isClosed()) {
            $this->closeAfterConflict(__(CreateSection::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();

        $this->academicYearId = $academicYear->id;
        $this->academicYearName = $academicYear->name;
        $this->showFormModal = true;
    }

    /**
     * Open the modal to edit a section in the current school, checking manageAny (403) before the ID (404).
     */
    #[On(self::OPEN_EDIT_EVENT)]
    public function openEditModal(mixed $sectionId): void
    {
        $this->authorize('manageAny', Section::class);

        $section = $this->findSchoolSectionOrFail($sectionId);

        $this->authorize('update', $section);

        if ($section->academicYear->isClosed()) {
            $this->closeAfterConflict(__(UpdateSection::CLOSED_YEAR_MESSAGE));

            return;
        }

        $this->resetForm();

        $this->editingId = $section->id;
        $this->academicYearId = $section->academic_year_id;
        $this->academicYearName = $section->academicYear->name;
        $this->isIdentityLocked = $section->hasLinkedData();
        $this->editingOriginalClassId = $section->class_id;
        $this->editingOriginalClassName = $section->schoolClass->name;
        $this->editingOriginalName = $section->name;
        $this->editingOriginalClassTeacherId = $section->class_teacher_user_id;
        $this->editingOriginalClassTeacherName = $section->classTeacher?->name;
        $this->editingVersion = $section->versionToken();
        $this->form->fillFromSection($section);
        $this->showFormModal = true;
    }

    /**
     * Create or update a section through the hardened action layer.
     */
    public function save(CreateSection $createSection, UpdateSection $updateSection): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $saved = $this->editingId === null
            ? $this->createNewSection($actor, $createSection)
            : $this->updateExistingSection($actor, $updateSection);

        if ($saved) {
            $this->resetForm();
            $this->dispatch(self::SECTIONS_CHANGED_EVENT);
        }
    }

    /**
     * Determine whether the authenticated user may add sections.
     */
    #[Computed]
    public function canCreate(): bool
    {
        return auth()->user()?->can('create', Section::class) ?? false;
    }

    /**
     * Determine whether the authenticated user may assign or unassign class teachers.
     */
    #[Computed]
    public function canAssignClassTeacher(): bool
    {
        return auth()->user()?->can('assignClassTeacher', Section::class) ?? false;
    }

    /**
     * Get the active classes a section can be created in or moved to.
     *
     * @return Collection<int, SchoolClass>
     */
    #[Computed]
    public function activeClasses(): Collection
    {
        return SchoolClass::query()
            ->select(['id', 'school_id', 'name', 'sort_order', 'status'])
            ->active()
            ->ordered()
            ->get();
    }

    /**
     * Load active staff members eligible to serve as class teachers, teachers first.
     *
     * @return Collection<int, Membership>
     */
    #[Computed]
    public function activeClassTeacherCandidates(): Collection
    {
        if (! $this->canAssignClassTeacher) {
            return new Collection;
        }

        $schoolId = CurrentSchool::idOrFail();
        $guardName = (string) config('auth.defaults.guard', 'web');

        return TenantPermissions::runForTeamId($schoolId, static fn (): Collection => Membership::query()
            ->where('school_id', $schoolId)
            ->effectivelyActiveStaff()
            ->withSchoolRole(SchoolRole::staffCases(), $schoolId)
            ->with([
                'user:id,name',
                'user.roles' => static function ($query) use ($schoolId, $guardName): void {
                    $query->where('roles.guard_name', $guardName)
                        ->wherePivot('school_id', $schoolId)
                        ->where(static function ($roleScope) use ($schoolId): void {
                            $roleScope->whereNull('roles.school_id')
                                ->orWhere('roles.school_id', $schoolId);
                        });
                },
                'staffProfile:id,school_id,membership_id,status',
            ])
            ->get()
            ->sortBy(static function (Membership $membership): string {
                $priority = $membership->staffRole() === SchoolRole::Teacher ? '0' : '1';
                $name = strtolower($membership->user->name ?? '');

                return "{$priority}|{$name}";
            })
            ->values());
    }

    /**
     * Get the user IDs of the class teacher candidates.
     *
     * @return list<string>
     */
    #[Computed]
    public function activeClassTeacherUserIds(): array
    {
        $ids = [];

        foreach ($this->activeClassTeacherCandidates as $candidate) {
            $ids[] = $candidate->user_id;
        }

        return $ids;
    }

    /**
     * Map candidate user IDs to their translated school role label for the class teacher dropdown.
     *
     * @return array<string, string|null>
     */
    #[Computed]
    public function activeClassTeacherRoleLabels(): array
    {
        return TenantPermissions::runForTeamId(CurrentSchool::idOrFail(), function (): array {
            $labels = [];

            foreach ($this->activeClassTeacherCandidates as $candidate) {
                $labels[$candidate->user_id] = $candidate->staffRole()?->label();
            }

            return $labels;
        });
    }

    /**
     * Render the section create/edit modal.
     */
    public function render(): View
    {
        return view('livewire.academics.section-form-modal');
    }

    /**
     * Clear form inputs, editing target, and validation state, and close the modal.
     */
    private function resetForm(): void
    {
        $this->reset([
            'editingId',
            'academicYearId',
            'academicYearName',
            'isIdentityLocked',
            'editingOriginalClassId',
            'editingOriginalClassName',
            'editingOriginalName',
            'editingOriginalClassTeacherId',
            'editingOriginalClassTeacherName',
            'editingVersion',
        ]);
        $this->resetValidation();
        $this->form->resetState();
        $this->showFormModal = false;
    }

    /**
     * Persist a new section in the locked academic year.
     */
    private function createNewSection(User $actor, CreateSection $createSection): bool
    {
        abort_unless($this->canCreate, 403);

        try {
            $createSection->handle(
                $actor,
                $this->form->payload($this->academicYearId ?? '', includeClassTeacher: $this->canAssignClassTeacher),
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to add sections.'));

            return false;
        } catch (ValidationException $exception) {
            if (in_array(__(CreateSection::CLOSED_YEAR_MESSAGE), $exception->errors()['academic_year_id'] ?? [], true)) {
                $this->closeAfterConflict(__(CreateSection::CLOSED_YEAR_MESSAGE));

                return false;
            }

            $this->form->applyValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Section created.'));

        return true;
    }

    /**
     * Persist edits to the locked section target while preserving concurrency and linked-data rules.
     */
    private function updateExistingSection(User $actor, UpdateSection $updateSection): bool
    {
        try {
            $section = $this->findSchoolSectionOrFail($this->editingId);

            $updateSection->handle(
                $actor,
                $section,
                $this->form->payload(
                    $section->academic_year_id,
                    $this->editingVersion,
                    includeClassTeacher: $this->canAssignClassTeacher,
                ),
            );
        } catch (AuthorizationException) {
            $this->closeAfterConflict(__('You no longer have permission to edit this section.'));

            return false;
        } catch (ModelNotFoundException) {
            $this->closeAfterConflict(__('This section no longer exists.'));

            return false;
        } catch (ValidationException $exception) {
            $this->applyUpdateValidationException($exception);

            return false;
        }

        Flux::toast(variant: 'success', text: __('Section updated.'));

        return true;
    }

    /**
     * Show update validation errors, closing the modal for a year closed elsewhere and locking class and
     * name when the server reports linked records.
     */
    private function applyUpdateValidationException(ValidationException $exception): void
    {
        $errors = $exception->errors();

        if (in_array(__(UpdateSection::CLOSED_YEAR_MESSAGE), $errors['academic_year_id'] ?? [], true)) {
            $this->closeAfterConflict(__(UpdateSection::CLOSED_YEAR_MESSAGE));

            return;
        }

        $lockedMessage = __(UpdateSection::LINKED_IDENTITY_LOCKED_MESSAGE);

        // A record-level error means the section changed elsewhere, so the tab re-reads it too.
        if (array_key_exists('section', $errors)) {
            $this->dispatch(self::SECTIONS_CHANGED_EVENT);
        } elseif (
            ! $this->isIdentityLocked
            && (in_array($lockedMessage, $errors['class_id'] ?? [], true) || in_array($lockedMessage, $errors['name'] ?? [], true))
        ) {
            $this->isIdentityLocked = true;

            if ($this->editingOriginalClassId !== null) {
                $this->form->class_id = $this->editingOriginalClassId;
            }

            if ($this->editingOriginalName !== null) {
                $this->form->name = $this->editingOriginalName;
            }
        }

        $this->form->applyValidationException($exception);
    }

    /**
     * Close the modal, refresh the tab, and explain why the save could not continue.
     */
    private function closeAfterConflict(string $message): void
    {
        $this->resetForm();
        $this->dispatch(self::SECTIONS_CHANGED_EVENT);
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Resolve an academic year from the current school or abort cleanly for tampered input.
     */
    private function findSchoolAcademicYearOrFail(mixed $academicYearId): AcademicYear
    {
        $trimmedId = is_string($academicYearId) ? trim($academicYearId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', CurrentSchool::idOrFail())
            ->whereKey($trimmedId)
            ->firstOrFail(['id', 'school_id', 'name', 'closed_at']);
    }

    /**
     * Resolve a section belonging to the current school or abort cleanly for tampered input.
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
                'classTeacher:id,name',
            ])
            ->firstOrFail();
    }
}
