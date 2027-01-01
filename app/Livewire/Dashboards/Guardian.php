<?php

namespace App\Livewire\Dashboards;

use App\Enums\AttendanceStatus;
use App\Enums\SchoolRole;
use App\Livewire\Dashboards\Concerns\AuthorizesDashboardRole;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Queries\ParentPortalQuery;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Dashboard and standalone Family portal for parents and guardians (the Parent role).
 *
 * Named Guardian because PHP does not allow a class called Parent. When embedded inside
 * the dashboard route, it also renders the General dashboard so pure Parents preserve the
 * welcome card; when visited directly via {school}/family, it stays standalone so dual-role
 * staff+parents do not see staff or teacher tiles.
 *
 * @phpstan-import-type ParentChildSnapshot from ParentPortalQuery
 *
 * @property-read School $school
 * @property-read AcademicYear|null $currentAcademicYear
 * @property-read Collection<int, Student> $children
 * @property-read Student|null $selectedChild
 * @property-read ParentChildSnapshot|null $childSnapshot
 */
#[Title('Family portal')]
class Guardian extends Component
{
    use AuthorizesDashboardRole;

    #[Locked]
    public bool $isDashboardEmbedded = false;

    public mixed $selectedStudentId = '';

    private bool $currentAcademicYearLoaded = false;

    private ?AcademicYear $resolvedCurrentAcademicYear = null;

    /**
     * Allow only a Parent of the current school, on every request.
     */
    public function boot(): void
    {
        $this->ensureUserHoldsRole(SchoolRole::Parent);
    }

    /**
     * Initialize embedded mode and select the first linked child when available.
     */
    public function mount(): void
    {
        $this->isDashboardEmbedded = request()->routeIs('dashboard');
        $this->selectedStudentId = $this->defaultChildId();
    }

    /**
     * Ensure any tampered client state falls back to an owned child on every request.
     */
    public function hydrate(): void
    {
        $this->normalizeSelectedStudentId();
    }

    /**
     * Validate direct Livewire updates to selectedStudentId against linked children.
     */
    public function updatedSelectedStudentId(): void
    {
        $this->normalizeSelectedStudentId();
        unset($this->selectedChild, $this->childSnapshot);
    }

    /**
     * Switch the currently displayed child when owned by the signed-in guardian in this school.
     */
    public function selectChild(mixed $studentId): void
    {
        if (! is_string($studentId) || ! Str::isUlid($studentId) || ! $this->children->contains('id', $studentId)) {
            $this->normalizeSelectedStudentId();
            unset($this->selectedChild, $this->childSnapshot);

            return;
        }

        $this->selectedStudentId = $studentId;
        unset($this->selectedChild, $this->childSnapshot);
    }

    /**
     * Get the currently scoped school.
     */
    #[Computed]
    public function school(): School
    {
        return CurrentSchool::getOrFail();
    }

    /**
     * Get the current school's active academic year, if one is marked current.
     */
    #[Computed]
    public function currentAcademicYear(): ?AcademicYear
    {
        if (! $this->currentAcademicYearLoaded) {
            $this->resolvedCurrentAcademicYear = AcademicYear::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $this->school->id)
                ->current()
                ->first();
            $this->currentAcademicYearLoaded = true;
        }

        return $this->resolvedCurrentAcademicYear;
    }

    /**
     * Load all linked children (Active, Left, PassedOut) for the current user in this school.
     *
     * @return Collection<int, Student>
     */
    #[Computed]
    public function children(): Collection
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return collect();
        }

        return app(ParentPortalQuery::class)->childrenForUser($this->school->id, $user);
    }

    /**
     * Resolve the currently selected child after validating membership in the user's linked children.
     */
    #[Computed]
    public function selectedChild(): ?Student
    {
        if (! is_string($this->selectedStudentId) || ! Str::isUlid($this->selectedStudentId)) {
            return null;
        }

        $child = $this->children->firstWhere('id', $this->selectedStudentId);

        return $child instanceof Student ? $child : null;
    }

    /**
     * Load the portal snapshot (enrollment, attendance, and fee ledger) for the selected child.
     *
     * @return ParentChildSnapshot|null
     */
    #[Computed]
    public function childSnapshot(): ?array
    {
        $selectedChild = $this->selectedChild;
        $user = auth()->user();

        if (! $selectedChild instanceof Student || ! $user instanceof User) {
            return null;
        }

        return app(ParentPortalQuery::class)->childPortalSnapshot(
            schoolId: $this->school->id,
            user: $user,
            studentId: $selectedChild->id,
        );
    }

    /**
     * Format a compact class/section summary for child switcher chips without issuing extra queries.
     */
    public function enrollmentSummaryForChild(Student $child): ?string
    {
        $enrollment = app(ParentPortalQuery::class)->resolvePrimaryEnrollment($child);

        if (! $enrollment instanceof Enrollment) {
            return null;
        }

        return $enrollment->section->schoolClass->name.' – '.$enrollment->section->name;
    }

    /**
     * Map an attendance status to its Flux badge color.
     */
    public function attendanceBadgeColor(AttendanceStatus $status): string
    {
        return match ($status) {
            AttendanceStatus::Present => 'green',
            AttendanceStatus::Absent => 'rose',
            AttendanceStatus::Late, AttendanceStatus::HalfDay => 'amber',
            AttendanceStatus::Leave => 'sky',
        };
    }

    /**
     * Render the parent portal view.
     */
    public function render(): View
    {
        return view('livewire.dashboards.guardian');
    }

    /**
     * Reset selectedStudentId to a valid linked child or empty string when tampered or missing.
     */
    private function normalizeSelectedStudentId(): void
    {
        if (
            ! is_string($this->selectedStudentId)
            || ! Str::isUlid($this->selectedStudentId)
            || ! $this->children->contains('id', $this->selectedStudentId)
        ) {
            $this->selectedStudentId = $this->defaultChildId();
        }
    }

    /**
     * Resolve the default child ID (first linked child, or empty string when none exist).
     */
    private function defaultChildId(): string
    {
        $firstChild = $this->children->first();

        return $firstChild instanceof Student ? $firstChild->id : '';
    }
}
