<?php

namespace App\Livewire\Students;

use App\Actions\Students\AdmitStudent;
use App\Actions\Students\SuggestAdmissionNumber;
use App\Enums\GuardianRelationship;
use App\Livewire\Forms\StudentForm;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\AcademicYear;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\Student;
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
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Collection<int, AcademicYear> $openAcademicYears
 * @property-read Collection<int, Section> $sections
 * @property-read array<int, list<array{id: string, name: string, mobile: string, label: string}>> $siblingSuggestions
 */
#[Title('Admit student')]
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
     */
    public function boot(): void
    {
        if ($schoolId = CurrentSchool::id()) {
            setPermissionsTeamId($schoolId);
        }

        $this->authorize('create', Student::class);
    }

    /**
     * Prepare defaults (admission number suggestion, current date, first guardian row).
     */
    public function mount(SuggestAdmissionNumber $suggestAdmissionNumber): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->form->fillDefaults(
            suggestedAdmissionNo: $suggestAdmissionNumber->handle($actor) ?? '',
            defaultAdmissionDate: $this->school->today()->format('d/m/Y'),
        );

        $openYears = $this->openAcademicYears;
        $defaultYear = $openYears->firstWhere('is_current', true) ?? $openYears->first();
        $this->academic_year_id = $defaultYear !== null ? $defaultYear->id : '';

        $this->guardians = [
            [
                'name' => '',
                'mobile' => '',
                'email' => '',
                'occupation' => '',
                'relationship' => GuardianRelationship::Father->value,
                'is_primary' => true,
            ],
        ];
        $this->linkedGuardianIds = [null];
        $this->linkedGuardianLabels = [null];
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

        $this->guardians[] = [
            'name' => '',
            'mobile' => '',
            'email' => '',
            'occupation' => '',
            'relationship' => GuardianRelationship::Mother->value,
            'is_primary' => false,
        ];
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
        $this->authorize('create', Student::class);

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
     * Validate UI dates, submit admission atomically through AdmitStudent, and redirect to the new profile.
     */
    public function save(AdmitStudent $admitStudent): void
    {
        $this->authorize('create', Student::class);

        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $this->resetValidation();
        $this->form->resetValidation();

        $admissionDate = $this->parseUiDateOrFail('form.admission_date', $this->form->admission_date);
        $dateOfBirth = $this->parseUiDateOrFail('form.date_of_birth', $this->form->date_of_birth);

        $studentPayload = $this->form->profilePayload($admissionDate, $dateOfBirth, $this->canViewSensitive);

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

        $academicYearId = is_string($this->academic_year_id) ? trim($this->academic_year_id) : '';
        $selectedYear = $academicYearId !== '' && Str::isUlid($academicYearId)
            ? AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $this->school->id)
                ->find($academicYearId)
            : null;
        $enrolledOn = $selectedYear instanceof AcademicYear
            ? $selectedYear->resolveEnrollmentDate($admissionDate)->toDateString()
            : $admissionDate;

        try {
            $student = $admitStudent->handle(
                $actor,
                $studentPayload,
                $guardiansPayload,
                [
                    'academic_year_id' => $academicYearId,
                    'class_id' => is_string($this->class_id) ? trim($this->class_id) : '',
                    'section_id' => is_string($this->section_id) ? trim($this->section_id) : '',
                    'roll_number' => $this->roll_number,
                    'enrolled_on' => $enrolledOn,
                ],
                (bool) filter_var($this->consent_confirmed, FILTER_VALIDATE_BOOLEAN),
            );
        } catch (ValidationException $exception) {
            $this->applyAdmitValidationException($exception);

            return;
        }

        Flux::toast(variant: 'success', text: __('Student admitted cleanly.'));

        $this->redirect(
            route('students.show', ['school' => $this->school->id, 'student' => $student->id]),
            navigate: true,
        );
    }

    /**
     * Get open (non-closed) academic years for enrollment placement with minimal columns.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function openAcademicYears(): Collection
    {
        return AcademicYear::query()
            ->select(['id', 'school_id', 'name', 'starts_on', 'is_current', 'closed_at'])
            ->whereNull('closed_at')
            ->orderByDesc('is_current')
            ->orderByDesc('starts_on')
            ->get();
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
     * Route action validation errors cleanly onto either the nested StudentForm or root placement/guardian fields.
     */
    private function applyAdmitValidationException(ValidationException $exception): void
    {
        $this->resetValidation();
        $this->form->resetValidation();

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
