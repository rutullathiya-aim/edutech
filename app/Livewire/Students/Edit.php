<?php

namespace App\Livewire\Students;

use App\Actions\Fees\Data\GenerateFeeChargesResult;
use App\Actions\Students\AttachGuardian;
use App\Actions\Students\ChangeSection;
use App\Actions\Students\DetachGuardian;
use App\Actions\Students\MarkStudentLeft;
use App\Actions\Students\SetPrimaryGuardian;
use App\Actions\Students\UpdateStudent;
use App\Enums\GuardianRelationship;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read School $school
 * @property-read bool $canViewSensitive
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
    public ?string $leaveSyncMessage = null;

    #[Locked]
    public string $leaveSyncVariant = 'success';

    public string $admission_no = '';

    public string $admission_date = '';

    public string $name = '';

    public string $date_of_birth = '';

    public string $gender = '';

    public string $nationality = 'Indian';

    public string $mother_tongue = '';

    public string $blood_group = '';

    public string $address_line = '';

    public string $city = '';

    public string $state = '';

    public string $pincode = '';

    public string $previous_school = '';

    public string $previous_tc_no = '';

    public string $social_category = '';

    public string $religion = '';

    public string $apaar_id = '';

    public string $pen = '';

    public string $aadhaar_last4 = '';

    public string $class_id = '';

    public string $section_id = '';

    public string $roll_number = '';

    public string $new_guardian_name = '';

    public string $new_guardian_mobile = '';

    public string $new_guardian_email = '';

    public string $new_guardian_occupation = '';

    public string $new_guardian_relationship = GuardianRelationship::Mother->value;

    public bool $new_guardian_is_primary = false;

    public string $replacementPrimaryGuardianId = '';

    public string $leaveDate = '';

    public bool $showDetachPrimaryModal = false;

    /**
     * Re-authorize student updates on every Livewire request once the target record is bound.
     */
    public function boot(): void
    {
        if ($this->studentId !== '') {
            $this->authorize('update', $this->findSchoolStudentOrFail($this->studentId));
        }
    }

    /**
     * Authorize editing the student and hydrate profile, enrollment, and sensitive fields cleanly.
     */
    public function mount(Student $student): void
    {
        $this->authorize('update', $student);

        $this->studentId = $student->id;
        $this->leaveDate = CurrentSchool::getOrFail()->today()->toDateString();

        $student->load([
            'enrollments' => static function ($query): void {
                $query->with([
                    'academicYear:id,school_id,name,starts_on,closed_at,is_current',
                    'section:id,school_id,class_id,academic_year_id,name',
                ]);
            },
        ]);

        $this->admission_no = $student->admission_no;
        $this->admission_date = IndianDate::format($student->admission_date);
        $this->name = $student->name;
        $this->date_of_birth = IndianDate::format($student->date_of_birth);
        $this->gender = $student->gender->value;
        $this->nationality = $student->nationality;
        $this->mother_tongue = $student->mother_tongue ?? '';
        $this->blood_group = $student->blood_group->value ?? '';
        $this->address_line = $student->address_line ?? '';
        $this->city = $student->city ?? '';
        $this->state = $student->state->value ?? '';
        $this->pincode = $student->pincode ?? '';
        $this->previous_school = $student->previous_school ?? '';
        $this->previous_tc_no = $student->previous_tc_no ?? '';

        if ($this->canViewSensitive) {
            $this->social_category = $student->social_category->value ?? '';
            $this->religion = $student->religion ?? '';
            $this->apaar_id = $student->apaar_id ?? '';
            $this->pen = $student->pen ?? '';
            $this->aadhaar_last4 = $student->aadhaar_last4 ?? '';
        }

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
     * Reset section selection when class changes.
     */
    public function updatedClassId(): void
    {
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
     * Save student profile updates via UpdateStudent.
     */
    public function saveProfile(UpdateStudent $updateStudent): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);

        $admissionDate = $this->parseUiDateOrFail('admission_date', $this->admission_date);
        $dateOfBirth = $this->parseUiDateOrFail('date_of_birth', $this->date_of_birth);

        $payload = [
            'admission_no' => $this->admission_no,
            'admission_date' => $admissionDate,
            'name' => $this->name,
            'date_of_birth' => $dateOfBirth,
            'gender' => $this->gender,
            'nationality' => $this->nationality,
            'mother_tongue' => $this->mother_tongue,
            'blood_group' => $this->blood_group,
            'address_line' => $this->address_line,
            'city' => $this->city,
            'state' => $this->state,
            'pincode' => $this->pincode,
            'previous_school' => $this->previous_school,
            'previous_tc_no' => $this->previous_tc_no,
        ];

        if ($this->canViewSensitive) {
            $payload['social_category'] = $this->social_category;
            $payload['religion'] = $this->religion;
            $payload['apaar_id'] = $this->apaar_id;
            $payload['pen'] = $this->pen;
            $payload['aadhaar_last4'] = $this->aadhaar_last4;
        }

        $updateStudent->handle($actor, $student, $payload);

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

        if ($this->currentEnrollmentId === null) {
            return;
        }

        if (! Str::isUlid($this->currentEnrollmentId)) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$this->currentEnrollmentId]);
        }

        $enrollment = Enrollment::query()
            ->where('student_id', $this->studentId)
            ->findOrFail($this->currentEnrollmentId);
        $this->authorize('update', $enrollment);

        $this->validate([
            'section_id' => ['bail', 'required', 'string'],
            'roll_number' => ['bail', 'nullable', 'integer', 'min:1', 'max:65535'],
        ]);

        if (! Str::isUlid($this->section_id)) {
            throw (new ModelNotFoundException)->setModel(Section::class, [$this->section_id]);
        }

        $section = Section::query()
            ->where('academic_year_id', $enrollment->academic_year_id)
            ->findOrFail($this->section_id);

        $rollNumber = trim($this->roll_number) !== '' ? (int) trim($this->roll_number) : null;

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
        $student = $this->student;
        $this->authorize('update', $student);

        if (! is_string($guardianId) || ! Str::isUlid($guardianId)) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardianId]);
        }

        $linkedTarget = $student->studentGuardians->firstWhere('guardian_id', $guardianId);

        if ($linkedTarget === null) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardianId]);
        }

        $this->detachingPrimaryGuardianId = $guardianId;
        $firstEligibleReplacement = $student->studentGuardians
            ->first(static fn ($link): bool => $link->guardian_id !== $guardianId && $link->guardian->mobile !== null);

        $this->replacementPrimaryGuardianId = $firstEligibleReplacement !== null ? $firstEligibleReplacement->guardian_id : '';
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

        if ($this->detachingPrimaryGuardianId === null) {
            return;
        }

        $student = $this->findSchoolStudentOrFail($this->studentId);
        $this->authorize('update', $student);
        $guardian = $this->findSchoolGuardianOrFail($this->detachingPrimaryGuardianId);
        $replacement = $this->replacementPrimaryGuardianId !== ''
            ? $this->findSchoolGuardianOrFail($this->replacementPrimaryGuardianId)
            : null;

        $detachGuardian->handle($actor, $student, $guardian, $replacement);

        $this->reset(['showDetachPrimaryModal', 'detachingPrimaryGuardianId', 'replacementPrimaryGuardianId']);
        $this->clearComputedCaches();
        Flux::toast(variant: 'success', text: __('Primary guardian replaced and previous link removed.'));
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

        try {
            $result = $markStudentLeft->handle($actor, $enrollment, $this->leaveDate);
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
     * Load the editable student with guardian links and enrollments.
     */
    #[Computed]
    public function student(): Student
    {
        return Student::query()
            ->with([
                'studentGuardians' => static function ($query): void {
                    $query->orderByDesc('is_primary')
                        ->with('guardian:id,school_id,name,mobile,email,occupation');
                },
                'enrollments.academicYear:id,school_id,name,starts_on,closed_at,is_current',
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
        if ($this->currentAcademicYearId === null || $this->class_id === '') {
            return new Collection;
        }

        return Section::query()
            ->where('academic_year_id', $this->currentAcademicYearId)
            ->where('class_id', $this->class_id)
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
        unset($this->student, $this->activeEnrollment, $this->sections, $this->siblingSuggestions);
    }

    /**
     * Resolve a student belonging to the current school or fail with 404.
     *
     * @throws ModelNotFoundException<Student>
     */
    private function findSchoolStudentOrFail(mixed $studentId): Student
    {
        if (! is_string($studentId) || ! Str::isUlid($studentId)) {
            throw (new ModelNotFoundException)->setModel(Student::class, [$studentId]);
        }

        return Student::query()->findOrFail($studentId);
    }

    /**
     * Resolve a guardian belonging to the current school or fail with 404.
     *
     * @throws ModelNotFoundException<Guardian>
     */
    private function findSchoolGuardianOrFail(mixed $guardianId): Guardian
    {
        if (! is_string($guardianId) || ! Str::isUlid($guardianId)) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardianId]);
        }

        return Guardian::query()->whereKey($guardianId)->firstOrFail();
    }
}
