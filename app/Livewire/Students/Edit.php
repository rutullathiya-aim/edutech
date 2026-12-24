<?php

namespace App\Livewire\Students;

use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Actions\Students\AttachGuardian;
use App\Actions\Students\ChangeSection;
use App\Actions\Students\DetachGuardian;
use App\Actions\Students\MarkStudentLeft;
use App\Actions\Students\SetPrimaryGuardian;
use App\Actions\Students\UpdateGuardian;
use App\Actions\Students\UpdateStudent;
use App\Enums\GuardianRelationship;
use App\Livewire\Forms\StudentForm;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read School $school
 * @property-read bool $canViewSensitive
 * @property-read bool $canManage
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Student $student
 * @property-read Enrollment|null $activeEnrollment
 * @property-read Collection<int, Section> $sections
 * @property-read list<array{id: string, name: string, mobile: string, label: string}> $siblingSuggestions
 */
#[Title('Edit student')]
class Edit extends Component
{
    use InteractsWithStudentScreens;

    #[Locked]
    public string $studentId = '';

    #[Locked]
    public ?string $editingVersion = null;

    #[Locked]
    public ?string $currentEnrollmentId = null;

    #[Locked]
    public ?string $currentAcademicYearId = null;

    #[Locked]
    public ?string $linkedGuardianId = null;

    #[Locked]
    public ?string $linkedGuardianLabel = null;

    #[Locked]
    public ?string $detachingPrimaryGuardianId = null;

    #[Locked]
    public ?string $editingGuardianId = null;

    #[Locked]
    public bool $editingGuardianHasPortalAccount = false;

    #[Locked]
    public bool $editingGuardianIsPrimary = false;

    #[Locked]
    public ?string $leaveSyncMessage = null;

    #[Locked]
    public string $leaveSyncVariant = 'success';

    public StudentForm $form;

    public mixed $class_id = '';

    public mixed $section_id = '';

    public mixed $roll_number = '';

    public mixed $new_guardian_name = '';

    public mixed $new_guardian_mobile = '';

    public mixed $new_guardian_email = '';

    public mixed $new_guardian_occupation = '';

    public mixed $new_guardian_relationship = GuardianRelationship::Mother->value;

    public mixed $new_guardian_is_primary = false;

    public mixed $replacementPrimaryGuardianId = '';

    public mixed $edit_guardian_name = '';

    public mixed $edit_guardian_mobile = '';

    public mixed $edit_guardian_email = '';

    public mixed $edit_guardian_occupation = '';

    public mixed $leaveDate = '';

    public bool $showDetachPrimaryModal = false;

    public bool $showEditGuardianModal = false;

    /**
     * Re-authorize student updates on every Livewire request once the target record is bound.
     */
    public function boot(): void
    {
        if ($schoolId = CurrentSchool::id()) {
            setPermissionsTeamId($schoolId);
        }

        if ($this->studentId !== '') {
            $this->authorize('update', $this->findSchoolStudentOrFail($this->studentId));
        }
    }

    /**
     * Authorize editing the student and hydrate profile, enrollment, and sensitive fields cleanly.
     */
    public function mount(Student $student): void
    {
        if ($student->school_id !== $this->school->id) {
            abort(404);
        }

        $this->authorize('update', $student);

        $this->studentId = $student->id;
        $this->editingVersion = $student->versionToken();
        $this->leaveDate = $this->school->today()->toDateString();

        $student->load([
            'enrollments' => static function ($query): void {
                $query->with([
                    'academicYear:id,school_id,name,starts_on,closed_at,is_current',
                    'section:id,school_id,class_id,academic_year_id,name',
                ]);
            },
        ]);

        $this->form->fillFromStudent($student, $this->canViewSensitive);

        $activeEnrollment = $student->enrollments
            ->filter(static fn (Enrollment $row): bool => $row->isActive())
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();

        if ($activeEnrollment instanceof Enrollment) {
            $this->currentEnrollmentId = $activeEnrollment->id;
            $this->currentAcademicYearId = $activeEnrollment->academic_year_id;
            $this->class_id = $activeEnrollment->section->class_id;
            $this->section_id = $activeEnrollment->section_id;
            $this->roll_number = $activeEnrollment->roll_number !== null ? (string) $activeEnrollment->roll_number : '';
        }
    }

    /**
     * Reset detach-modal state when closed or block unauthorized client opens.
     */
    public function updatedShowDetachPrimaryModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManage || $this->detachingPrimaryGuardianId === null) {
            $this->resetDetachModal();
        }
    }

    /**
     * Reset edit-guardian modal state when closed or block unauthorized client opens.
     */
    public function updatedShowEditGuardianModal(mixed $value): void
    {
        if ($value !== true || ! $this->canManage || $this->editingGuardianId === null) {
            $this->resetEditGuardianModal();
        }
    }

    /**
     * Normalize class selection and reset section selection when class changes.
     */
    public function updatedClassId(): void
    {
        $this->class_id = is_string($this->class_id) && Str::isUlid(trim($this->class_id))
            ? trim($this->class_id)
            : '';
        $this->section_id = '';
        unset($this->sections);
    }

    /**
     * Invalidate sibling suggestions when the mobile field updates.
     */
    public function updatedNewGuardianMobile(): void
    {
        unset($this->siblingSuggestions);
    }

    /**
     * Save student profile updates via UpdateStudent with optimistic concurrency verification.
     */
    public function saveProfile(UpdateStudent $updateStudent): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        $this->resetValidation();
        $this->form->resetValidation();

        $admissionDate = $this->parseUiDateOrFail('form.admission_date', $this->form->admission_date);
        $dateOfBirth = $this->parseUiDateOrFail('form.date_of_birth', $this->form->date_of_birth);

        $payload = $this->form->profilePayload(
            admissionDateDb: $admissionDate,
            dateOfBirthDb: $dateOfBirth,
            includeSensitive: $this->canViewSensitive,
            expectedVersion: $this->editingVersion,
        );

        try {
            $updatedStudent = $updateStudent->handle($actor, $student, $payload);
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return;
        }

        $this->editingVersion = $updatedStudent->versionToken();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Student profile updated.'));
    }

    /**
     * Move the active enrollment in place to another section in the same academic year.
     */
    public function saveSection(ChangeSection $changeSection): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        if ($this->currentEnrollmentId === null) {
            return;
        }

        if (! Str::isUlid($this->currentEnrollmentId)) {
            abort(404);
        }

        $enrollment = Enrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('student_id', $student->id)
            ->findOrFail($this->currentEnrollmentId);
        $this->authorize('update', $enrollment);

        $this->validate([
            'section_id' => ['bail', 'required', 'string'],
            'roll_number' => ['bail', 'nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        $sectionId = is_string($this->section_id) ? trim($this->section_id) : '';

        if (! Str::isUlid($sectionId)) {
            abort(404);
        }

        $section = Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $enrollment->academic_year_id)
            ->findOrFail($sectionId);

        $rollNumber = is_string($this->roll_number) && trim($this->roll_number) !== ''
            ? (int) trim($this->roll_number)
            : (is_int($this->roll_number) ? $this->roll_number : null);

        $changeSection->handle($actor, $enrollment, $section, $rollNumber);

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Section placement updated.'));
    }

    /**
     * Select an existing school guardian via server-side school-scoped lookup for attaching as a sibling guardian.
     */
    public function linkExistingGuardian(mixed $guardianId): void
    {
        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        $guardian = $this->findSchoolGuardianOrFail($guardianId);

        $this->linkedGuardianId = $guardian->id;
        $this->linkedGuardianLabel = $guardian->name.($guardian->mobile !== null ? " ({$guardian->mobile})" : '');
        $this->new_guardian_name = $guardian->name;
        $this->new_guardian_mobile = $guardian->mobile ?? '';
        $this->new_guardian_email = $guardian->email ?? '';
        $this->new_guardian_occupation = $guardian->occupation ?? '';

        unset($this->siblingSuggestions);
    }

    /**
     * Clear the locked sibling guardian link to enter a brand-new guardian instead.
     */
    public function unlinkExistingGuardian(): void
    {
        $this->authorize('update', $this->findSchoolStudentOrFail($this->studentId));

        $this->linkedGuardianId = null;
        $this->linkedGuardianLabel = null;
        $this->new_guardian_name = '';
        $this->new_guardian_email = '';
        $this->new_guardian_occupation = '';

        unset($this->siblingSuggestions);
    }

    /**
     * Attach a new or linked existing guardian to the student via AttachGuardian.
     */
    public function attachGuardian(AttachGuardian $attachGuardian): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        try {
            $attachGuardian->handle($actor, $student, [
                'guardian_id' => $this->linkedGuardianId,
                'name' => $this->new_guardian_name,
                'mobile' => $this->new_guardian_mobile,
                'email' => $this->new_guardian_email,
                'occupation' => $this->new_guardian_occupation,
                'relationship' => $this->new_guardian_relationship,
                'is_primary' => $this->new_guardian_is_primary,
            ]);
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'name', 'guardian_id', 'guardians' => 'new_guardian_name',
                    'mobile' => 'new_guardian_mobile',
                    'email' => 'new_guardian_email',
                    'occupation' => 'new_guardian_occupation',
                    'relationship' => 'new_guardian_relationship',
                    'is_primary' => 'new_guardian_is_primary',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->reset([
            'new_guardian_name',
            'new_guardian_mobile',
            'new_guardian_email',
            'new_guardian_occupation',
            'new_guardian_is_primary',
            'linkedGuardianId',
            'linkedGuardianLabel',
        ]);
        $this->new_guardian_relationship = GuardianRelationship::Mother->value;
        $this->clearComputedCaches();

        Flux::toast(variant: 'success', text: __('Guardian linked.'));
    }

    /**
     * Promote another linked guardian to primary contact via SetPrimaryGuardian.
     */
    public function setPrimaryGuardian(mixed $guardianId, SetPrimaryGuardian $setPrimaryGuardian): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);
        $guardian = $this->findSchoolGuardianOrFail($guardianId);

        $setPrimaryGuardian->handle($actor, $student, $guardian);

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Primary guardian updated.'));
    }

    /**
     * Detach a non-primary guardian link via DetachGuardian.
     */
    public function detachGuardian(mixed $guardianId, DetachGuardian $detachGuardian): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);
        $guardian = $this->findSchoolGuardianOrFail($guardianId);

        $detachGuardian->handle($actor, $student, $guardian);

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Guardian removed.'));
    }

    /**
     * Open confirmation modal to choose a replacement primary before detaching the current primary guardian.
     */
    public function openDetachPrimaryModal(mixed $guardianId): void
    {
        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        if (! is_string($guardianId) || ! Str::isUlid(trim($guardianId))) {
            abort(404);
        }

        $trimmedGuardianId = trim($guardianId);
        $linkedTarget = $this->student->studentGuardians->firstWhere('guardian_id', $trimmedGuardianId);

        if ($linkedTarget === null) {
            abort(404);
        }

        $this->detachingPrimaryGuardianId = $trimmedGuardianId;
        $firstEligibleReplacement = $this->student->studentGuardians
            ->first(static fn ($link): bool => $link->guardian_id !== $trimmedGuardianId && $link->guardian->mobile !== null);

        $this->replacementPrimaryGuardianId = $firstEligibleReplacement !== null ? $firstEligibleReplacement->guardian_id : '';
        $this->resetValidation();
        $this->showDetachPrimaryModal = true;
    }

    /**
     * Replace the primary contact and detach the previous primary guardian atomically.
     */
    public function confirmDetachPrimary(DetachGuardian $detachGuardian): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        if ($this->detachingPrimaryGuardianId === null) {
            return;
        }

        $guardian = $this->findSchoolGuardianOrFail($this->detachingPrimaryGuardianId);
        $replacementId = is_string($this->replacementPrimaryGuardianId) ? trim($this->replacementPrimaryGuardianId) : '';
        $replacement = $replacementId !== ''
            ? $this->findSchoolGuardianOrFail($replacementId)
            : null;

        $detachGuardian->handle($actor, $student, $guardian, $replacement);

        $this->resetDetachModal();
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Primary guardian replaced and previous link removed.'));
    }

    /**
     * Reset the detach-primary modal fields cleanly.
     */
    public function resetDetachModal(): void
    {
        $this->reset(['showDetachPrimaryModal', 'detachingPrimaryGuardianId', 'replacementPrimaryGuardianId']);
        $this->resetValidation();
    }

    /**
     * Open the modal to edit a linked guardian's school directory details.
     */
    public function openEditGuardianModal(mixed $guardianId): void
    {
        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        $guardian = $this->findSchoolGuardianOrFail($guardianId);
        $this->authorize('update', $guardian);

        $linkedTarget = $this->student->studentGuardians->firstWhere('guardian_id', $guardian->id);

        if ($linkedTarget === null) {
            abort(404);
        }

        $this->editingGuardianId = $guardian->id;
        $this->editingGuardianHasPortalAccount = $guardian->user_id !== null;
        $this->editingGuardianIsPrimary = StudentGuardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('guardian_id', $guardian->id)
            ->where('is_primary', true)
            ->exists();
        $this->edit_guardian_name = $guardian->name;
        $this->edit_guardian_mobile = $guardian->mobile ?? '';
        $this->edit_guardian_email = $guardian->email ?? '';
        $this->edit_guardian_occupation = $guardian->occupation ?? '';
        $this->resetValidation();
        $this->showEditGuardianModal = true;
    }

    /**
     * Save directory updates for the selected guardian via UpdateGuardian.
     */
    public function saveGuardian(UpdateGuardian $updateGuardian): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        if ($this->editingGuardianId === null) {
            return;
        }

        $guardian = $this->findSchoolGuardianOrFail($this->editingGuardianId);
        $this->authorize('update', $guardian);

        $linkedTarget = $this->student->studentGuardians->firstWhere('guardian_id', $guardian->id);

        if ($linkedTarget === null) {
            abort(404);
        }

        try {
            $result = $updateGuardian->handle($actor, $guardian, [
                'name' => $this->edit_guardian_name,
                'mobile' => $this->edit_guardian_mobile,
                'email' => $this->edit_guardian_email,
                'occupation' => $this->edit_guardian_occupation,
            ]);
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = match ($key) {
                    'name' => 'edit_guardian_name',
                    'mobile' => 'edit_guardian_mobile',
                    'email' => 'edit_guardian_email',
                    'occupation' => 'edit_guardian_occupation',
                    default => $key,
                };
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->resetEditGuardianModal();
        $this->clearComputedCaches();

        if ($result['revoked_pending_invitation']) {
            Flux::toast(
                variant: 'warning',
                text: __('Guardian updated. Their pending portal invitation was revoked because contact details changed.'),
            );

            return;
        }

        Flux::toast(variant: 'success', text: __('Guardian updated.'));
    }

    /**
     * Reset the edit-guardian modal fields cleanly.
     */
    public function resetEditGuardianModal(): void
    {
        $this->reset([
            'showEditGuardianModal',
            'editingGuardianId',
            'editingGuardianHasPortalAccount',
            'editingGuardianIsPrimary',
            'edit_guardian_name',
            'edit_guardian_mobile',
            'edit_guardian_email',
            'edit_guardian_occupation',
        ]);
        $this->resetValidation();
    }

    /**
     * Build a clear detach warning when removing a guardian from their sole student in this school will unlink portal access or revoke an open invitation.
     */
    public function guardianDetachWarning(Guardian $guardian): ?string
    {
        if ((int) ($guardian->getAttribute('school_students_count') ?? 0) !== 1) {
            return null;
        }

        $hasPortalAccount = $guardian->user_id !== null;
        $hasOpenInvitation = (int) ($guardian->getAttribute('open_invitations_count') ?? 0) > 0;

        if ($hasPortalAccount && $hasOpenInvitation) {
            return __('Only linked student in this school: removing this guardian will unlink their parent portal account and revoke their pending invitation.');
        }

        if ($hasPortalAccount) {
            return __('Only linked student in this school: removing this guardian will unlink their parent portal account.');
        }

        if ($hasOpenInvitation) {
            return __('Only linked student in this school: removing this guardian will revoke their pending portal invitation.');
        }

        return null;
    }

    /**
     * Resolve the detach warning for the primary guardian currently staged for removal, if applicable.
     */
    public function detachingPrimaryGuardianDetachWarning(): ?string
    {
        if ($this->detachingPrimaryGuardianId === null) {
            return null;
        }

        $link = $this->student->studentGuardians->firstWhere('guardian_id', $this->detachingPrimaryGuardianId);

        return $link !== null ? $this->guardianDetachWarning($link->guardian) : null;
    }

    /**
     * Mark the student's active enrollment as left and cancel unpaid post-leave fee charges when permitted.
     */
    public function markStudentLeft(MarkStudentLeft $markStudentLeft): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        $enrollment = $this->activeEnrollment;

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('No active enrollment found to mark left.'));

            return;
        }

        $rawLeaveDate = is_string($this->leaveDate) ? $this->leaveDate : '';

        try {
            $result = $markStudentLeft->handle($actor, $enrollment, $rawLeaveDate);
        } catch (ValidationException $exception) {
            $mapped = [];

            foreach ($exception->errors() as $key => $messages) {
                $targetKey = $key === 'left_on' ? 'leaveDate' : $key;
                $mapped[$targetKey] = $messages;
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->currentEnrollmentId = null;
        $this->currentAcademicYearId = null;
        $this->editingVersion = $student->fresh()?->versionToken() ?? $this->editingVersion;
        $this->clearComputedCaches();

        if ($result->feeSyncSkipped) {
            $this->leaveSyncVariant = 'warning';
            $this->leaveSyncMessage = __("Student marked as left. Fees not synced; ask an admin to sync this student's charges.");

            Flux::toast(variant: 'warning', text: $this->leaveSyncMessage);

            return;
        }

        if ($result->feeSyncError !== null) {
            $this->leaveSyncVariant = 'danger';
            $this->leaveSyncMessage = __('Student marked as left, but fee sync failed: :error', [
                'error' => $result->feeSyncError,
            ]);

            Flux::toast(variant: 'danger', text: $this->leaveSyncMessage);

            return;
        }

        $cancelled = $result->feeSyncResult instanceof GenerateFeeChargesResult
            ? $result->feeSyncResult->chargesCancelled
            : 0;
        $skippedPaid = $result->feeSyncResult instanceof GenerateFeeChargesResult
            ? $result->feeSyncResult->chargesSkippedPaid
            : 0;

        $this->leaveSyncVariant = $skippedPaid > 0 ? 'warning' : 'success';
        $this->leaveSyncMessage = __(
            'Student marked as left. Fee sync complete: :cancelled charge(s) cancelled, :skippedPaid paid charge(s) kept.',
            ['cancelled' => $cancelled, 'skippedPaid' => $skippedPaid],
        );

        Flux::toast(variant: $this->leaveSyncVariant, text: $this->leaveSyncMessage);
    }

    /**
     * Determine whether the signed-in user may edit this student record.
     */
    #[Computed]
    public function canManage(): bool
    {
        return auth()->user()?->can('update', $this->student) ?? false;
    }

    /**
     * Load the editable student with guardian links and enrollments cleanly scoped to the school.
     */
    #[Computed]
    public function student(): Student
    {
        $schoolId = $this->school->id;

        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->with([
                'studentGuardians' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->orderByDesc('is_primary')
                        ->with([
                            'guardian' => static function ($guardianQuery) use ($schoolId): void {
                                $guardianQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->select(['id', 'school_id', 'user_id', 'name', 'mobile', 'email', 'occupation'])
                                    ->withCount([
                                        'studentGuardians as school_students_count' => static fn ($countQuery) => $countQuery
                                            ->withoutGlobalScope(SchoolScope::class)
                                            ->where('school_id', $schoolId),
                                        'invitations as open_invitations_count' => static fn ($countQuery) => $countQuery
                                            ->withoutGlobalScope(SchoolScope::class)
                                            ->where('school_id', $schoolId)
                                            ->open(),
                                    ]);
                            },
                        ]);
                },
                'enrollments' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->with('academicYear:id,school_id,name,starts_on,closed_at,is_current');
                },
            ])
            ->findOrFail($this->studentId);
    }

    /**
     * Load the student's active enrollment currently staged for section updates.
     */
    #[Computed]
    public function activeEnrollment(): ?Enrollment
    {
        if ($this->currentEnrollmentId === null || ! Str::isUlid($this->currentEnrollmentId)) {
            return null;
        }

        return Enrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('student_id', $this->studentId)
            ->with(['academicYear', 'section.schoolClass'])
            ->find($this->currentEnrollmentId);
    }

    /**
     * Get sections in the current enrollment's academic year and selected active class.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        $yearId = $this->currentAcademicYearId ?? '';
        $classId = is_string($this->class_id) ? trim($this->class_id) : '';

        if ($yearId === '' || $classId === '' || ! Str::isUlid($yearId) || ! Str::isUlid($classId)) {
            return new Collection;
        }

        return Section::query()
            ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'name'])
            ->where('academic_year_id', $yearId)
            ->where('class_id', $classId)
            ->orderBy('name')
            ->get();
    }

    /**
     * Search matching guardians in this school for sibling linking by mobile number.
     *
     * @return list<array{id: string, name: string, mobile: string, label: string}>
     */
    #[Computed]
    public function siblingSuggestions(): array
    {
        if ($this->linkedGuardianId !== null) {
            return [];
        }

        $linkedIds = $this->student->studentGuardians->pluck('guardian_id')->all();

        return array_values(array_filter(
            $this->findSiblingGuardianSuggestions($this->new_guardian_mobile),
            static fn (array $suggestion): bool => ! in_array($suggestion['id'], $linkedIds, true),
        ));
    }

    /**
     * Render the edit student view.
     */
    public function render(): View
    {
        return view('livewire.students.edit');
    }

    /**
     * Clear memoized student, enrollment, section, and sibling lookup caches after mutations.
     */
    private function clearComputedCaches(): void
    {
        unset($this->student, $this->activeEnrollment, $this->sections, $this->siblingSuggestions, $this->canManage);
    }

    /**
     * Resolve a student belonging to the current school or abort cleanly if tampered input is not a valid ULID.
     */
    private function findSchoolStudentOrFail(mixed $studentId): Student
    {
        $trimmedId = is_string($studentId) ? trim($studentId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->whereKey($trimmedId)
            ->firstOrFail();
    }

    /**
     * Resolve a guardian belonging to the current school or abort cleanly if tampered input is not a valid ULID.
     */
    private function findSchoolGuardianOrFail(mixed $guardianId): Guardian
    {
        $trimmedId = is_string($guardianId) ? trim($guardianId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        return Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->whereKey($trimmedId)
            ->firstOrFail();
    }
}
