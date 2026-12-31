<?php

namespace App\Livewire\Students\Show;

use App\Enums\StudentTab;
use App\Livewire\Students\GuardianFormModal;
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
use Livewire\Attributes\On;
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
#[On(GuardianFormModal::GUARDIAN_CHANGED_EVENT)]
class Index extends Component
{
    #[Locked]
    public string $studentId = '';

    #[Locked]
    #[Url(as: 'tab', keep: true, history: false)]
    public string $activeTab = StudentTab::Overview->value;

    /**
     * Re-authorize viewing access on every Livewire request (403 before 404).
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        $this->authorize('viewAny', Student::class);

        if ($this->studentId !== '') {
            if (! Str::isUlid($this->studentId)) {
                abort(404);
            }

            $this->authorize('view', $this->student);
        }
    }

    /**
     * Mount the profile shell for the requested student, aborting 404 for cross-school IDs.
     *
     * Accepts a Student|string union so Livewire skips implicit route-model binding; this lets
     * us enforce viewAny (403) before the tenant-scoped lookup (404) for anti-enumeration ordering.
     */
    public function mount(Student|string $student): void
    {
        $studentId = $student instanceof Student ? $student->id : trim($student);

        if (! Str::isUlid($studentId)) {
            abort(404);
        }

        $this->studentId = $studentId;
        $this->authorize('view', $this->student);

        // #[Url] has already copied ?tab= into activeTab (keeping the default for non-string values).
        $requestedTab = StudentTab::resolve($this->activeTab);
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
    public function setTab(mixed $tab = StudentTab::Overview->value): void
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
            'photo_path',
            'documents_received',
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
                        ->with('guardian:id,school_id,name,mobile');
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
            ->sortByDesc(static fn (Enrollment $row): string => $row->recencySortKey())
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
