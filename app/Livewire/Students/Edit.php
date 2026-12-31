<?php

namespace App\Livewire\Students;

use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Actions\Students\AttachGuardian;
use App\Actions\Students\ChangeSection;
use App\Actions\Students\Data\ChangeSectionResult;
use App\Actions\Students\DetachGuardian;
use App\Actions\Students\MarkStudentLeft;
use App\Actions\Students\SetPrimaryGuardian;
use App\Actions\Students\UpdateStudent;
use App\Enums\FeeSyncOutcome;
use App\Enums\GuardianRelationship;
use App\Livewire\Forms\StudentForm;
use App\Livewire\Students\Concerns\DescribesGuardianDetachWarnings;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\Enrollment;
use App\Models\ExamMark;
use App\Models\FeeCharge;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read School $school
 * @property-read bool $canViewSensitive
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Student $student
 * @property-read Enrollment|null $activeEnrollment
 * @property-read Collection<int, Section> $sections
 * @property-read bool $isClassChange
 * @property-read bool $hasExamMarks
 * @property-read array{paid_paise: int, owed_due_paise: int} $enrollmentFeePosition
 * @property-read bool $canViewFees
 * @property-read bool $canCorrectIdentity
 * @property-read bool $isIdentityChange
 * @property-read list<array{id: string, name: string, mobile: string, label: string}> $siblingSuggestions
 */
#[Title('Edit student')]
class Edit extends Component
{
    use DescribesGuardianDetachWarnings;
    use InteractsWithStudentScreens;

    /** Name of the Flux modal confirming the mark-left action. */
    private const string MARK_LEFT_MODAL = 'mark-student-left-modal';

    /** Name of the Flux modal confirming an admission withdrawal. */
    private const string WITHDRAW_MODAL = 'withdraw-admission-modal';

    #[Locked]
    public string $studentId = '';

    /** Server-locked optimistic-concurrency token for profile updates. */
    #[Locked]
    public ?string $editingVersion = null;

    #[Locked]
    public ?string $currentEnrollmentId = null;

    #[Locked]
    public ?string $currentAcademicYearId = null;

    /** Server-locked optimistic-concurrency token for section placement updates. */
    #[Locked]
    public ?string $enrollmentVersion = null;

    #[Locked]
    public ?string $linkedGuardianId = null;

    #[Locked]
    public ?string $linkedGuardianLabel = null;

    #[Locked]
    public ?string $leaveSyncMessage = null;

    #[Locked]
    public string $leaveSyncVariant = 'success';

    public StudentForm $form;

    public mixed $class_id = '';

    public mixed $section_id = '';

    public mixed $roll_number = '';

    /** Confirms that moving to a section of another class is a deliberate class correction. */
    public mixed $confirmClassChange = false;

    public mixed $new_guardian_name = '';

    public mixed $new_guardian_mobile = '';

    public mixed $new_guardian_email = '';

    public mixed $new_guardian_occupation = '';

    public mixed $new_guardian_relationship = GuardianRelationship::Mother->value;

    public mixed $new_guardian_is_primary = false;

    public mixed $leaveDate = '';

    /** Why the student is leaving (a LeavingReason value). Not locked because it is bound with wire:model. */
    public mixed $leavingReason = '';

    /** Optional leaving remarks; required for some reasons. Not locked because it is bound with wire:model. */
    public mixed $leavingRemarks = '';

    /** Date the admission was withdrawn. Not locked because it is bound with wire:model. */
    public mixed $withdrawalDate = '';

    /** Optional withdrawal remarks. Not locked because it is bound with wire:model. */
    public mixed $withdrawalRemarks = '';

    /**
     * Re-authorize student editing on every Livewire request (403 before 404).
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Student::class);

        if ($this->studentId !== '') {
            $this->authorize('update', $this->student);
        }
    }

    /**
     * Mount the editor for the requested student and hydrate profile and placement fields.
     *
     * Accepts a Student|string union so Livewire skips implicit route-model binding; this lets us enforce
     * StudentsManage (403) before the tenant-scoped lookup (404) for anti-enumeration ordering.
     */
    public function mount(Student|string $student): void
    {
        $this->authorize('manageAny', Student::class);

        $studentId = $student instanceof Student ? $student->id : trim($student);

        if (! Str::isUlid($studentId)) {
            abort(404);
        }

        $this->studentId = $studentId;

        $resolvedStudent = $this->student;
        $this->authorize('update', $resolvedStudent);

        $this->editingVersion = $resolvedStudent->versionToken();
        $this->leaveDate = $this->school->today()->toDateString();
        $this->withdrawalDate = $this->leaveDate;
        $this->form->fillFromStudent($resolvedStudent, $this->canViewSensitive);
        $this->syncPlacementState();
    }

    /**
     * Re-read guardian links after a guardian modal saved or found them changed elsewhere.
     */
    #[On(GuardianFormModal::GUARDIAN_CHANGED_EVENT)]
    public function refreshGuardians(): void
    {
        unset($this->student, $this->siblingSuggestions);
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
        $this->confirmClassChange = false;
        unset($this->sections, $this->isClassChange);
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
        $actor = $this->actorOrFail();

        $this->resetValidation();

        try {
            $result = $updateStudent->handle(
                $actor,
                $this->student,
                $this->form->profilePayload($this->canViewSensitive, $this->editingVersion),
            );
        } catch (ValidationException $exception) {
            $this->form->applyValidationException($exception);

            return;
        }

        $this->editingVersion = $result->student->versionToken();
        $this->form->correction_reason = '';
        $this->clearComputedCaches();

        if (! $result->changed) {
            Flux::toast(text: __('No changes to save.'));

            return;
        }

        Flux::toast(variant: 'success', text: $result->identityCorrected
            ? __('Student profile updated and the correction recorded.')
            : __('Student profile updated.'));
    }

    /**
     * Move the active enrollment in place to another section in the same academic year.
     */
    public function saveSection(ChangeSection $changeSection): void
    {
        $actor = $this->actorOrFail();
        $enrollment = $this->activeEnrollment;

        if (! $enrollment instanceof Enrollment) {
            $this->refreshAfterConflict(__('This student no longer has an active enrollment.'));

            return;
        }

        $this->validate([
            'section_id' => ['bail', 'required', 'string'],
            'roll_number' => ['bail', 'nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        $sectionId = is_string($this->section_id) ? trim($this->section_id) : '';

        if (! Str::isUlid($sectionId)) {
            abort(404);
        }

        $rollNumber = is_string($this->roll_number) && trim($this->roll_number) !== ''
            ? (int) trim($this->roll_number)
            : (is_int($this->roll_number) ? $this->roll_number : null);

        try {
            $section = Section::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $this->school->id)
                ->where('academic_year_id', $enrollment->academic_year_id)
                ->findOrFail($sectionId);

            $result = $changeSection->handle(
                $actor,
                $enrollment,
                $section,
                $rollNumber,
                $this->enrollmentVersion ?? '',
                allowClassChange: $this->confirmClassChange === true,
            );
        } catch (AuthorizationException) {
            $this->refreshAfterConflict(__('You no longer have permission to change this placement.'));

            return;
        } catch (ModelNotFoundException) {
            $this->refreshAfterConflict(__('This placement or section changed in another session. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            if (Arr::only($exception->errors(), ['section_id', 'roll_number']) === []) {
                $this->refreshAfterConflict($exception->validator->errors()->first());

                return;
            }

            throw $exception;
        }

        $this->clearComputedCaches();
        $this->syncPlacementState();
        $this->confirmClassChange = false;

        [$variant, $message] = $this->describePlacementChange($result);
        Flux::toast(variant: $variant, text: $message);
    }

    /**
     * Select an existing school guardian via server-side school-scoped lookup for attaching as a sibling guardian.
     */
    public function linkExistingGuardian(mixed $guardianId): void
    {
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
        $actor = $this->actorOrFail();

        $this->resetValidation();

        try {
            $attachGuardian->handle($actor, $this->student, [
                'guardian_id' => $this->linkedGuardianId,
                'name' => $this->new_guardian_name,
                'mobile' => $this->new_guardian_mobile,
                'email' => $this->new_guardian_email,
                'occupation' => $this->new_guardian_occupation,
                'relationship' => $this->new_guardian_relationship,
                'is_primary' => $this->new_guardian_is_primary,
            ]);
        } catch (AuthorizationException) {
            $this->refreshAfterConflict(__('You no longer have permission to change this student\'s guardians.'));

            return;
        } catch (ModelNotFoundException) {
            $this->refreshAfterConflict(__('The selected guardian is no longer available. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $fieldErrors = Arr::only($exception->errors(), ['name', 'mobile', 'email', 'occupation', 'relationship', 'is_primary']);

            if ($fieldErrors === []) {
                $this->refreshAfterConflict($exception->validator->errors()->first());

                return;
            }

            throw ValidationException::withMessages(
                Arr::mapWithKeys($fieldErrors, static fn (array $messages, string $key): array => ['new_guardian_'.$key => $messages]),
            );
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
        $actor = $this->actorOrFail();
        $guardian = $this->findSchoolGuardianOrFail($guardianId);

        try {
            $setPrimaryGuardian->handle($actor, $this->student, $guardian);
        } catch (AuthorizationException|ModelNotFoundException|ValidationException $exception) {
            $this->refreshAfterGuardianActionFailure($exception);

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Primary guardian updated.'));
    }

    /**
     * Detach a non-primary guardian link via DetachGuardian.
     */
    public function detachGuardian(mixed $guardianId, DetachGuardian $detachGuardian): void
    {
        $actor = $this->actorOrFail();
        $guardian = $this->findSchoolGuardianOrFail($guardianId);

        try {
            $detachGuardian->handle($actor, $this->student, $guardian);
        } catch (AuthorizationException|ModelNotFoundException|ValidationException $exception) {
            $this->refreshAfterGuardianActionFailure($exception);

            return;
        }

        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Guardian removed.'));
    }

    /**
     * Mark the student's active enrollment as left with the reason, and cancel unpaid charges falling due after the leaving date.
     */
    public function markStudentLeft(MarkStudentLeft $markStudentLeft): void
    {
        $actor = $this->actorOrFail();

        Flux::modal(self::MARK_LEFT_MODAL)->close();
        $this->resetValidation();

        $enrollment = $this->activeEnrollment;

        if (! $enrollment instanceof Enrollment) {
            $this->refreshAfterConflict(__('This student no longer has an active enrollment.'));

            return;
        }

        $rawLeaveDate = is_string($this->leaveDate) ? $this->leaveDate : '';

        try {
            $result = $markStudentLeft->handle(
                $actor,
                $enrollment,
                $rawLeaveDate,
                reason: is_string($this->leavingReason) ? $this->leavingReason : null,
                remarks: is_string($this->leavingRemarks) ? $this->leavingRemarks : null,
            );
        } catch (AuthorizationException) {
            $this->refreshAfterConflict(__('You no longer have permission to mark this student as left.'));

            return;
        } catch (ModelNotFoundException) {
            $this->refreshAfterConflict(__('This enrollment changed in another session. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (array_key_exists('enrollment', $errors)) {
                $this->refreshAfterConflict($exception->validator->errors()->first('enrollment'));

                return;
            }

            $mapped = [];

            foreach ($errors as $key => $messages) {
                $targetKey = match ($key) {
                    'left_on', 'academic_year_id' => 'leaveDate',
                    'leaving_reason' => 'leavingReason',
                    'leaving_remarks' => 'leavingRemarks',
                    default => $key,
                };
                $mapped[$targetKey] = [...($mapped[$targetKey] ?? []), ...$messages];
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->clearComputedCaches();
        $this->editingVersion = $this->student->versionToken();
        $this->syncPlacementState();

        $this->leavingReason = '';
        $this->leavingRemarks = '';

        if ($result->feeSyncSkipped) {
            $this->announceLeaveSync('success', __('Student marked as left. No fee structure is set up for this class, so there were no fee charges to update.'));

            return;
        }

        if ($result->feeSyncFailed) {
            $this->announceLeaveSync('danger', __("Student marked as left, but the fee sync failed and was logged. Ask an admin to sync this student's charges."));

            return;
        }

        $cancelled = $result->feeSyncResult instanceof GenerateFeeChargesResult
            ? $result->feeSyncResult->chargesCancelled
            : 0;
        $skippedPaid = $result->feeSyncResult instanceof GenerateFeeChargesResult
            ? $result->feeSyncResult->chargesSkippedPaid
            : 0;

        $this->announceLeaveSync(
            $skippedPaid > 0 ? 'warning' : 'success',
            __(
                'Student marked as left. Fee sync complete: :cancelled charge(s) cancelled, :skippedPaid paid charge(s) kept.',
                ['cancelled' => $cancelled, 'skippedPaid' => $skippedPaid],
            ),
        );
    }

    /**
     * Withdraw the student's new admission: every unpaid charge is cancelled and paid amounts are kept for a refund.
     */
    public function withdrawAdmission(MarkStudentLeft $markStudentLeft): void
    {
        $actor = $this->actorOrFail();

        Flux::modal(self::WITHDRAW_MODAL)->close();
        $this->resetValidation();

        $enrollment = $this->activeEnrollment;

        if (! $enrollment instanceof Enrollment) {
            $this->refreshAfterConflict(__('This student no longer has an active enrollment.'));

            return;
        }

        try {
            $result = $markStudentLeft->withdrawAdmission(
                $actor,
                $enrollment,
                is_string($this->withdrawalDate) ? $this->withdrawalDate : '',
                remarks: is_string($this->withdrawalRemarks) ? $this->withdrawalRemarks : null,
            );
        } catch (AuthorizationException) {
            $this->refreshAfterConflict(__('You no longer have permission to withdraw this admission.'));

            return;
        } catch (ModelNotFoundException) {
            $this->refreshAfterConflict(__('This enrollment changed in another session. The page has been refreshed.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (array_key_exists('enrollment', $errors)) {
                $this->refreshAfterConflict($exception->validator->errors()->first('enrollment'));

                return;
            }

            $mapped = [];

            foreach ($errors as $key => $messages) {
                $targetKey = match ($key) {
                    'left_on', 'academic_year_id' => 'withdrawalDate',
                    'leaving_remarks' => 'withdrawalRemarks',
                    default => $key,
                };
                $mapped[$targetKey] = [...($mapped[$targetKey] ?? []), ...$messages];
            }

            throw ValidationException::withMessages($mapped);
        }

        $this->clearComputedCaches();
        $this->editingVersion = $this->student->versionToken();
        $this->syncPlacementState();
        $this->withdrawalRemarks = '';

        if ($result->feeSyncSkipped) {
            $this->announceLeaveSync('success', __('Admission withdrawn. No fee structure is set up for this class, so there were no fee charges to cancel.'));

            return;
        }

        if ($result->feeSyncFailed) {
            $this->announceLeaveSync('danger', __("Admission withdrawn, but the fee sync failed and was logged. Ask an admin to sync this student's charges."));

            return;
        }

        $cancelled = $result->feeSyncResult instanceof GenerateFeeChargesResult ? $result->feeSyncResult->chargesCancelled : 0;
        $skippedPaid = $result->feeSyncResult instanceof GenerateFeeChargesResult ? $result->feeSyncResult->chargesSkippedPaid : 0;

        $this->announceLeaveSync(
            $skippedPaid > 0 ? 'warning' : 'success',
            $skippedPaid > 0
                ? __('Admission withdrawn: :cancelled unpaid charge(s) cancelled. :skippedPaid paid charge(s) were kept; refund them under the school\'s refund policy.', ['cancelled' => $cancelled, 'skippedPaid' => $skippedPaid])
                : __('Admission withdrawn: :cancelled unpaid charge(s) cancelled.', ['cancelled' => $cancelled]),
        );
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
                        ->with([
                            'academicYear:id,school_id,name,starts_on,closed_at,is_current',
                            'section:id,school_id,class_id,academic_year_id,name',
                        ]);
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
        if ($this->currentEnrollmentId === null) {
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

        if ($yearId === '' || $classId === '' || ! Str::isUlid($classId)) {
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
     * Determine whether the selected class differs from the class of the active enrollment.
     */
    #[Computed]
    public function isClassChange(): bool
    {
        $enrollment = $this->activeEnrollment;
        $classId = is_string($this->class_id) ? trim($this->class_id) : '';

        return $enrollment instanceof Enrollment
            && $classId !== ''
            && $classId !== $enrollment->section->class_id;
    }

    /**
     * Determine whether any exam marks are already recorded for the active enrollment.
     */
    #[Computed]
    public function hasExamMarks(): bool
    {
        if ($this->currentEnrollmentId === null) {
            return false;
        }

        return ExamMark::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('enrollment_id', $this->currentEnrollmentId)
            ->exists();
    }

    /**
     * Determine whether the signed-in user may see fee amounts, which the leaving and withdrawal warnings show.
     */
    #[Computed]
    public function canViewFees(): bool
    {
        return auth()->user()?->can('viewAny', FeeCharge::class) ?? false;
    }

    /**
     * Sum what the active enrollment has paid and still owes on charges already due, for the leaving and withdrawal warnings.
     *
     * @return array{paid_paise: int, owed_due_paise: int}
     */
    #[Computed]
    public function enrollmentFeePosition(): array
    {
        if ($this->currentEnrollmentId === null) {
            return ['paid_paise' => 0, 'owed_due_paise' => 0];
        }

        $today = $this->school->today()->toDateString();

        $charges = FeeCharge::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('enrollment_id', $this->currentEnrollmentId)
            ->get(['id', 'amount_paise', 'concession_paise', 'paid_paise', 'due_date', 'cancelled_at']);

        return [
            'paid_paise' => (int) $charges->sum('paid_paise'),
            'owed_due_paise' => (int) $charges
                ->filter(static fn (FeeCharge $charge): bool => ! $charge->isCancelled() && $charge->due_date->toDateString() <= $today)
                ->sum(static fn (FeeCharge $charge): int => max(0, $charge->amount_paise - $charge->concession_paise - $charge->paid_paise)),
        ];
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
     * Determine whether the signed-in user may correct the student's name or date of birth.
     */
    #[Computed]
    public function canCorrectIdentity(): bool
    {
        return auth()->user()?->can('correctIdentity', $this->student) ?? false;
    }

    /**
     * Determine whether the form changes the name or date of birth, which needs a recorded reason.
     */
    #[Computed]
    public function isIdentityChange(): bool
    {
        $name = is_string($this->form->name) ? trim($this->form->name) : '';
        $dateOfBirth = is_string($this->form->date_of_birth) ? trim($this->form->date_of_birth) : '';

        return $name !== $this->student->name || $dateOfBirth !== $this->student->date_of_birth->toDateString();
    }

    /**
     * Render the edit student view.
     */
    public function render(): View
    {
        return view('livewire.students.edit');
    }

    /**
     * Resolve the signed-in user or abort when the session has no user.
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
     * Copy the newest active enrollment into the placement form, or clear it when the student has none.
     */
    private function syncPlacementState(): void
    {
        $activeEnrollment = $this->student->enrollments
            ->filter(static fn (Enrollment $row): bool => $row->isActive())
            ->sortByDesc(static fn (Enrollment $row): string => $row->recencySortKey())
            ->first();

        $this->currentEnrollmentId = $activeEnrollment?->id;
        $this->currentAcademicYearId = $activeEnrollment?->academic_year_id;
        $this->enrollmentVersion = $activeEnrollment?->versionToken();
        $this->class_id = $activeEnrollment !== null ? $activeEnrollment->section->class_id : '';
        $this->section_id = $activeEnrollment !== null ? $activeEnrollment->section_id : '';
        $this->roll_number = $activeEnrollment?->roll_number !== null ? (string) $activeEnrollment->roll_number : '';

        unset($this->activeEnrollment, $this->sections, $this->isClassChange, $this->hasExamMarks, $this->enrollmentFeePosition);
    }

    /**
     * Toast and refresh after a guardian action found its target changed, missing, or no longer permitted.
     *
     * @param  AuthorizationException|ModelNotFoundException<Model>|ValidationException  $exception
     */
    private function refreshAfterGuardianActionFailure(AuthorizationException|ModelNotFoundException|ValidationException $exception): void
    {
        $message = match (true) {
            $exception instanceof AuthorizationException => __('You no longer have permission to change this student\'s guardians.'),
            $exception instanceof ModelNotFoundException => __('This guardian is no longer linked to the student. The page has been refreshed.'),
            default => $exception->validator->errors()->first(),
        };

        $this->refreshAfterConflict($message);
    }

    /**
     * Re-read the student and placement, then explain in a toast why the action could not continue.
     */
    private function refreshAfterConflict(string $message): void
    {
        $this->clearComputedCaches();
        $this->syncPlacementState();
        Flux::toast(variant: 'danger', text: $message);
    }

    /**
     * Describe a saved placement, including how the fees were re-billed after a class correction.
     *
     * @return array{0: string, 1: string}
     */
    private function describePlacementChange(ChangeSectionResult $result): array
    {
        if (! $result->classChanged) {
            return ['success', __('Section placement updated.')];
        }

        return match ($result->feeSync?->outcome) {
            FeeSyncOutcome::Synced => ['success', __('Class corrected. The student\'s fees were billed again for the new class.')],
            FeeSyncOutcome::NotSetUp => ['warning', __('Class corrected. No fee structure is set up for the new class, so no fees were billed for it yet.')],
            default => ['danger', __("Class corrected, but the fee sync failed and was logged. Sync this student's charges from the Fees tab.")],
        };
    }

    /**
     * Keep the mark-left fee sync outcome on the page and repeat it in a toast.
     */
    private function announceLeaveSync(string $variant, string $message): void
    {
        $this->leaveSyncVariant = $variant;
        $this->leaveSyncMessage = $message;

        Flux::toast(variant: $variant, text: $message);
    }

    /**
     * Clear memoized student, enrollment, section, and sibling lookup caches after mutations.
     */
    private function clearComputedCaches(): void
    {
        unset($this->student, $this->activeEnrollment, $this->sections, $this->siblingSuggestions, $this->isClassChange, $this->hasExamMarks, $this->enrollmentFeePosition, $this->isIdentityChange);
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
