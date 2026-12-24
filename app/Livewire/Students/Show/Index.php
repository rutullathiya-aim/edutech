<?php

namespace App\Livewire\Students\Show;

use App\Enums\StudentTab;
use App\Models\Enrollment;
use App\Models\FeeCharge;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tabbed shell and summary header for viewing an individual student profile.
 *
 * @property-read School $school
 * @property-read Student $student
 * @property-read Enrollment|null $currentEnrollment
 * @property-read Guardian|null $primaryGuardian
 * @property-read bool $canManage
 * @property-read bool $canViewSensitive
 * @property-read bool $canViewFees
 * @property-read list<StudentTab> $tabs
 */
#[Title('Student profile')]
class Index extends Component
{
    #[Locked]
    public string $studentId = '';

    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = StudentTab::Profile->value;

    /**
     * Re-authorize viewing access on every Livewire request once bound.
     */
    public function boot(): void
    {
        if ($schoolId = CurrentSchool::id()) {
            setPermissionsTeamId($schoolId);
        }

        if ($this->studentId !== '') {
            if (! Str::isUlid($this->studentId)) {
                abort(404);
            }

            $this->authorize('view', $this->student);
        }
    }

    /**
     * Authorize viewing the student record and store only the locked primary key on component state.
     */
    public function mount(Student $student): void
    {
        if ($student->school_id !== $this->school->id) {
            abort(404);
        }

        $this->authorize('view', $student);

        $this->studentId = $student->id;
        unset($this->student);

        $requestedTab = StudentTab::resolve(request()->query('tab', $this->activeTab));
        $actor = auth()->user();
        $this->activeTab = $actor instanceof User && $requestedTab->isVisibleTo($actor)
            ? $requestedTab->value
            : StudentTab::default()->value;
    }

    /**
     * Reset the active tab if permissions for the current tab were revoked between requests.
     */
    public function hydrate(): void
    {
        $actor = auth()->user();
        $resolved = StudentTab::resolve($this->activeTab);

        if (! $actor instanceof User || ! $resolved->isVisibleTo($actor)) {
            $this->activeTab = StudentTab::default()->value;
        }
    }

    /**
     * Switch the active profile tab with explicit permission enforcement for restricted tabs.
     */
    public function setTab(mixed $tab = StudentTab::Profile->value): void
    {
        $resolved = StudentTab::resolve($tab);

        if ($resolved === StudentTab::Fees) {
            $this->authorize('viewAny', FeeCharge::class);
        }

        $this->activeTab = $resolved->value;
    }

    /**
     * Resolve the active tenant school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Load the student profile for the header and initial child tab, gating sensitive columns by policy.
     */
    #[Computed]
    public function student(): Student
    {
        $schoolId = $this->school->id;

        $selectColumns = [
            'id',
            'school_id',
            'admission_no',
            'admission_date',
            'name',
            'date_of_birth',
            'gender',
            'nationality',
            'mother_tongue',
            'blood_group',
            'address_line',
            'city',
            'state',
            'pincode',
            'previous_school',
            'previous_tc_no',
            'status',
            'consent_recorded_at',
            'consent_recorded_by',
            'created_at',
            'updated_at',
        ];

        if ($this->canViewSensitive) {
            $selectColumns = array_merge($selectColumns, Student::VIEW_SENSITIVE_FIELDS);
        }

        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->select($selectColumns)
            ->with([
                'consentRecordedBy:id,name',
                'enrollments' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->with([
                            'academicYear:id,school_id,name,starts_on,ends_on,is_current,closed_at',
                            'section:id,school_id,class_id,academic_year_id,name',
                            'section.schoolClass:id,school_id,name,sort_order',
                        ]);
                },
                'studentGuardians' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->orderByDesc('is_primary')
                        ->with([
                            'guardian:id,school_id,name,mobile,email,occupation',
                            'guardian.studentGuardians' => static function ($siblingLinkQuery) use ($schoolId): void {
                                $siblingLinkQuery->withoutGlobalScope(SchoolScope::class)
                                    ->where('school_id', $schoolId)
                                    ->with([
                                        'student:id,school_id,admission_no,name',
                                        'student.enrollments' => static function ($siblingEnrollmentQuery) use ($schoolId): void {
                                            $siblingEnrollmentQuery->withoutGlobalScope(SchoolScope::class)
                                                ->where('school_id', $schoolId)
                                                ->with([
                                                    'academicYear:id,school_id,is_current,starts_on',
                                                    'section:id,school_id,class_id,academic_year_id,name',
                                                    'section.schoolClass:id,school_id,name',
                                                ]);
                                        },
                                    ]);
                            },
                        ]);
                },
            ])
            ->findOrFail($this->studentId);
    }

    /**
     * Resolve the student's current or most recent enrollment for header summary metadata.
     */
    #[Computed]
    public function currentEnrollment(): ?Enrollment
    {
        return $this->student->enrollments
            ->sortByDesc(static fn (Enrollment $row): string => ($row->academicYear->is_current ? '1' : '0').$row->academicYear->starts_on->format('Y-m-d'))
            ->first();
    }

    /**
     * Resolve the student's primary guardian (or first linked guardian) for header summary metadata.
     */
    #[Computed]
    public function primaryGuardian(): ?Guardian
    {
        return ($this->student->studentGuardians->firstWhere('is_primary', true)
            ?? $this->student->studentGuardians->first())?->guardian;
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
     * Determine whether the signed-in user may view sensitive fields on this student.
     */
    #[Computed]
    public function canViewSensitive(): bool
    {
        return auth()->user()?->can('viewSensitive', Student::class) ?? false;
    }

    /**
     * Determine whether the signed-in user may view student fee ledgers.
     */
    #[Computed]
    public function canViewFees(): bool
    {
        return auth()->user()?->can('viewAny', FeeCharge::class) ?? false;
    }

    /**
     * Get the ordered tabs visible to the signed-in user.
     *
     * @return list<StudentTab>
     */
    #[Computed]
    public function tabs(): array
    {
        $user = auth()->user();

        return $user instanceof User ? StudentTab::visibleTo($user) : [];
    }

    /**
     * Render the student details shell view.
     */
    public function render(): View
    {
        return view('livewire.students.show.index');
    }
}
