<?php

namespace App\Livewire\Students;

use App\Actions\Fees\GenerateFeeCharges;
use App\Actions\Guardians\InviteGuardianPortal;
use App\Actions\Students\AdmitStudent;
use App\Actions\Students\SuggestAdmissionNumber;
use App\Enums\GuardianRelationship;
use App\Livewire\Forms\StudentForm;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Livewire\Students\Show\Guardians as StudentShowGuardians;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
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
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Collection<int, AcademicYear> $openAcademicYears
 * @property-read Collection<int, Section> $sections
 * @property-read array<int, list<array{id: string, name: string, mobile: string, label: string}>> $siblingSuggestions
 */
#[Title('Add student')]
class Create extends Component
{
    use InteractsWithStudentScreens;

    /**
     * @var list<string|null>
     */
    #[Locked]
    public array $linkedGuardianIds = [];

    /**
     * @var list<string|null>
     */
    #[Locked]
    public array $linkedGuardianLabels = [];

    public StudentForm $form;

    public mixed $academic_year_id = '';

    public mixed $class_id = '';

    public mixed $section_id = '';

    public mixed $roll_number = '';

    /**
     * @var list<array{name: string, mobile: string, email: string, occupation: string, relationship: string, is_primary: bool}>
     */
    public array $guardians = [];

    public mixed $consent_confirmed = false;

    /**
     * Re-authorize student admission access on every Livewire request.
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('create', Student::class);
    }

    /**
     * Prepare defaults (admission number suggestion, current date, father and mother guardian rows).
     */
    public function mount(SuggestAdmissionNumber $suggestAdmissionNumber): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->form->fillDefaults(
            suggestedAdmissionNo: $suggestAdmissionNumber->handle($actor) ?? '',
            defaultAdmissionDate: $this->school->today()->toDateString(),
        );

        $openYears = $this->openAcademicYears;
        $defaultYear = $openYears->firstWhere('is_current', true) ?? $openYears->first();
        $this->academic_year_id = $defaultYear !== null ? $defaultYear->id : '';

        $this->guardians = [
            $this->blankGuardianRow(GuardianRelationship::Father, isPrimary: true),
            $this->blankGuardianRow(GuardianRelationship::Mother, isPrimary: false),
        ];
        $this->linkedGuardianIds = [null, null];
        $this->linkedGuardianLabels = [null, null];
    }

    /**
     * Normalize year selection and reset section selection when the academic year changes.
     */
    public function updatedAcademicYearId(): void
    {
        $this->academic_year_id = is_string($this->academic_year_id) && Str::isUlid(trim($this->academic_year_id))
            ? trim($this->academic_year_id)
            : '';
        $this->section_id = '';
        unset($this->sections);
    }

    /**
     * Normalize class selection and reset section selection when the class changes.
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
     * Recompute sibling suggestions when guardian fields update.
     */
    public function updatedGuardians(): void
    {
        unset($this->siblingSuggestions);
    }

    /**
     * Add an additional guardian row up to 3 guardians.
     */
    public function addGuardian(): void
    {
        if (count($this->guardians) >= 3) {
            return;
        }

        $usedRelationships = array_column($this->guardians, 'relationship');
        $relationship = collect([GuardianRelationship::Father, GuardianRelationship::Mother])
            ->first(static fn (GuardianRelationship $candidate): bool => ! in_array($candidate->value, $usedRelationships, true))
            ?? GuardianRelationship::Guardian;

        $this->guardians[] = $this->blankGuardianRow($relationship, isPrimary: false);
        $this->linkedGuardianIds[] = null;
        $this->linkedGuardianLabels[] = null;
    }

    /**
     * Remove a guardian row while keeping at least one row and one primary selection.
     */
    public function removeGuardian(mixed $index): void
    {
        if (! is_int($index) || count($this->guardians) <= 1 || ! array_key_exists($index, $this->guardians)) {
            return;
        }

        $wasPrimary = $this->guardians[$index]['is_primary'];

        $guardians = $this->guardians;
        $linkedIds = $this->linkedGuardianIds;
        $linkedLabels = $this->linkedGuardianLabels;

        unset($guardians[$index], $linkedIds[$index], $linkedLabels[$index]);

        $guardians = array_values($guardians);

        if ($wasPrimary) {
            $guardians[0]['is_primary'] = true;
        }

        $this->guardians = $guardians;
        $this->linkedGuardianIds = array_values($linkedIds);
        $this->linkedGuardianLabels = array_values($linkedLabels);

        unset($this->siblingSuggestions);
    }

    /**
     * Select one guardian row as the student's primary contact.
     */
    public function setPrimaryGuardian(mixed $index): void
    {
        if (! is_int($index) || ! array_key_exists($index, $this->guardians)) {
            return;
        }

        foreach (array_keys($this->guardians) as $i) {
            $this->guardians[$i]['is_primary'] = ($i === $index);
        }
    }

    /**
     * Link an existing school guardian (re-fetched via school scope) onto the specified guardian row.
     */
    public function linkSiblingGuardian(mixed $index, mixed $guardianId): void
    {
        if (! is_int($index) || ! array_key_exists($index, $this->guardians)) {
            return;
        }

        $trimmedId = is_string($guardianId) ? trim($guardianId) : '';

        if (! Str::isUlid($trimmedId)) {
            abort(404);
        }

        $guardian = Guardian::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->whereKey($trimmedId)
            ->firstOrFail();

        $linkedIds = $this->linkedGuardianIds;
        $linkedLabels = $this->linkedGuardianLabels;
        $linkedIds[$index] = $guardian->id;
        $linkedLabels[$index] = $guardian->name.($guardian->mobile !== null ? " ({$guardian->mobile})" : '');

        $this->linkedGuardianIds = array_values($linkedIds);
        $this->linkedGuardianLabels = array_values($linkedLabels);
        $this->guardians[$index]['name'] = $guardian->name;
        $this->guardians[$index]['mobile'] = $guardian->mobile ?? '';
        $this->guardians[$index]['email'] = $guardian->email ?? '';
        $this->guardians[$index]['occupation'] = $guardian->occupation ?? '';

        unset($this->siblingSuggestions);
    }

    /**
     * Clear a linked sibling guardian so a new guardian record can be entered instead.
     */
    public function unlinkSiblingGuardian(mixed $index): void
    {
        if (! is_int($index) || ! array_key_exists($index, $this->guardians)) {
            return;
        }

        $linkedIds = $this->linkedGuardianIds;
        $linkedLabels = $this->linkedGuardianLabels;
        $linkedIds[$index] = null;
        $linkedLabels[$index] = null;

        $this->linkedGuardianIds = array_values($linkedIds);
        $this->linkedGuardianLabels = array_values($linkedLabels);
        $this->guardians[$index]['name'] = '';
        $this->guardians[$index]['email'] = '';
        $this->guardians[$index]['occupation'] = '';

        unset($this->siblingSuggestions);
    }

    /**
     * Submit admission atomically through AdmitStudent and redirect to the new profile.
     */
    public function save(AdmitStudent $admitStudent, InviteGuardianPortal $inviteGuardianPortal): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $studentPayload = $this->form->profilePayload($this->canViewSensitive);

        $guardiansPayload = [];

        foreach ($this->guardians as $index => $row) {
            $guardiansPayload[] = [
                'guardian_id' => $this->linkedGuardianIds[$index] ?? null,
                'name' => $row['name'],
                'mobile' => $row['mobile'],
                'email' => $row['email'],
                'occupation' => $row['occupation'],
                'relationship' => $row['relationship'],
                'is_primary' => $row['is_primary'],
            ];
        }

        try {
            $student = $admitStudent->handle(
                $actor,
                $studentPayload,
                $guardiansPayload,
                [
                    'academic_year_id' => is_string($this->academic_year_id) ? trim($this->academic_year_id) : '',
                    'class_id' => is_string($this->class_id) ? trim($this->class_id) : '',
                    'section_id' => is_string($this->section_id) ? trim($this->section_id) : '',
                    'roll_number' => $this->roll_number,
                ],
                (bool) filter_var($this->consent_confirmed, FILTER_VALIDATE_BOOLEAN),
            );
        } catch (ValidationException $exception) {
            $this->applyAdmitValidationException($exception);

            return;
        }

        $enrollment = $student->enrollments->first();
        $invite = $this->invitePrimaryGuardian($actor, $student, $inviteGuardianPortal);
        $hasWarning = $invite['status'] === 'failed';

        if ($enrollment instanceof Enrollment && ! app(GenerateFeeCharges::class)->hasStructureFor($enrollment->academicYear, $enrollment)) {
            $hasWarning = true;
            $message = __('Student admitted. No fee structure is set up for :class in :year yet, so no fees were billed. Fees are billed when charges are generated.', [
                'class' => $enrollment->section->schoolClass->name,
                'year' => $enrollment->academicYear->name,
            ]);
        } else {
            $message = __('Student admitted and fees billed.');
        }

        Flux::toast(
            variant: $hasWarning ? 'warning' : 'success',
            text: $invite['message'] !== null ? $message.' '.$invite['message'] : $message,
        );

        $routeParameters = ['school' => $this->school->id, 'student' => $student->id];

        if ($invite['status'] === 'link') {
            $routeParameters['tab'] = 'guardians';
        }

        $this->redirect(route('students.show', $routeParameters), navigate: true);
    }

    /**
     * Invite the new student's primary guardian to the parent portal, as adding a staff member invites them.
     *
     * An email invitation is sent at once. A mobile-only guardian gets a one-time activation link, kept in the
     * session for the Guardians tab to show once. A guardian who already has a portal login or a pending
     * invitation, or has no email or mobile, is skipped. A failed invitation leaves the admission in place.
     *
     * @return array{status: 'emailed'|'link'|'skipped'|'failed', message: string|null}
     */
    private function invitePrimaryGuardian(User $actor, Student $student, InviteGuardianPortal $inviteGuardianPortal): array
    {
        $guardian = StudentGuardian::query()
            ->where('student_id', $student->id)
            ->where('is_primary', true)
            ->with('guardian')
            ->first()
            ?->guardian;

        if (! $guardian instanceof Guardian || $guardian->user_id !== null) {
            return ['status' => 'skipped', 'message' => null];
        }

        if ($guardian->email === null && $guardian->mobile === null) {
            return ['status' => 'skipped', 'message' => __('Add an email address or mobile number for the primary guardian to invite them to the parent portal.')];
        }

        $hasPendingInvitation = Invitation::query()
            ->where('guardian_id', $guardian->id)
            ->open()
            ->get()
            ->contains(static fn (Invitation $invitation): bool => $invitation->isPending());

        if ($hasPendingInvitation) {
            return ['status' => 'skipped', 'message' => null];
        }

        try {
            $result = $inviteGuardianPortal->handle($actor, $guardian);
        } catch (ValidationException $exception) {
            return ['status' => 'failed', 'message' => __('The parent portal invitation was not sent: :reason Send it from the Guardians tab.', [
                'reason' => $exception->validator->errors()->first(),
            ])];
        }

        if ($result['activation_url'] === null) {
            return ['status' => 'emailed', 'message' => __('Parent portal invitation emailed to :name.', ['name' => $guardian->name])];
        }

        session()->put(StudentShowGuardians::ADMISSION_ACTIVATION_LINK_SESSION_KEY, [
            'invitation_id' => $result['invitation']->id,
            'activation_url' => $result['activation_url'],
        ]);

        return ['status' => 'link', 'message' => __('Share the parent portal activation link with :name.', ['name' => $guardian->name])];
    }

    /**
     * Get sections matching the selected open academic year and active class with minimal columns.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        $yearId = is_string($this->academic_year_id) ? trim($this->academic_year_id) : '';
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
     * Compute matching school guardians for unlinked rows based on normalized mobile input.
     *
     * @return array<int, list<array{id: string, name: string, mobile: string, label: string}>>
     */
    #[Computed]
    public function siblingSuggestions(): array
    {
        $suggestionsByRow = [];

        foreach ($this->guardians as $index => $row) {
            if (($this->linkedGuardianIds[$index] ?? null) !== null) {
                $suggestionsByRow[$index] = [];

                continue;
            }

            $suggestionsByRow[$index] = $this->findSiblingGuardianSuggestions($row['mobile']);
        }

        return $suggestionsByRow;
    }

    /**
     * Render the full-page admission form.
     */
    public function render(): View
    {
        return view('livewire.students.create');
    }

    /**
     * Build an empty guardian row for the admission form.
     *
     * @return array{name: string, mobile: string, email: string, occupation: string, relationship: string, is_primary: bool}
     */
    private function blankGuardianRow(GuardianRelationship $relationship, bool $isPrimary): array
    {
        return [
            'name' => '',
            'mobile' => '',
            'email' => '',
            'occupation' => '',
            'relationship' => $relationship->value,
            'is_primary' => $isPrimary,
        ];
    }

    /**
     * Route action validation errors cleanly onto either the nested StudentForm or root placement/guardian fields.
     */
    private function applyAdmitValidationException(ValidationException $exception): void
    {
        $this->resetValidation();

        foreach ($exception->errors() as $field => $messages) {
            $isProfileField = in_array($field, StudentForm::PROFILE_FIELDS, true);

            foreach ($messages as $message) {
                if ($isProfileField) {
                    $this->form->addError($field, $message);
                } else {
                    $this->addError($field, $message);
                }
            }
        }
    }
}
