<?php

namespace App\Livewire\Students\Show;

use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Tenant\CurrentSchool;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Enrollment history tab displaying all academic-year placements for the student.
 *
 * @property-read School $school
 * @property-read Student $student
 */
class History extends Component
{
    #[Locked]
    public string $studentId = '';

    private ?Student $resolvedStudent = null;

    /**
     * Re-authorize viewing access on every Livewire request once bound.
     *
     * Relies on SetCurrentSchool persistent middleware to manage Spatie team context cleanly via TenantPermissions.
     */
    public function boot(): void
    {
        if ($this->studentId !== '') {
            if (! Str::isUlid($this->studentId)) {
                abort(404);
            }

            $this->authorize('view', $this->student);
        }
    }

    /**
     * Mount the enrollment history tab, reusing the parent's loaded Student to avoid duplicate queries.
     */
    public function mount(Student $student): void
    {
        if ($student->school_id !== $this->school->id) {
            abort(404);
        }

        $this->authorize('view', $student);

        $this->studentId = $student->id;
        $this->resolvedStudent = $student;
        unset($this->student);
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
     * Load the student's enrollments ordered newest first strictly within the school without sensitive columns.
     */
    #[Computed]
    public function student(): Student
    {
        if ($this->resolvedStudent instanceof Student && $this->resolvedStudent->id === $this->studentId) {
            return $this->resolvedStudent;
        }

        $schoolId = $this->school->id;

        return $this->resolvedStudent = Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->select(['id', 'school_id', 'name', 'admission_no', 'status'])
            ->with([
                'enrollments' => static function ($query) use ($schoolId): void {
                    $query->withoutGlobalScope(SchoolScope::class)
                        ->where('school_id', $schoolId)
                        ->with([
                            'academicYear:id,school_id,name,starts_on,is_current',
                            'section:id,school_id,class_id,academic_year_id,name',
                            'section.schoolClass:id,school_id,name,sort_order',
                        ]);
                },
            ])
            ->findOrFail($this->studentId);
    }

    /**
     * Render the enrollment history tab view.
     */
    public function render(): View
    {
        return view('livewire.students.show.history');
    }
}
