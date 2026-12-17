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
 * Guardians tab displaying linked contacts and sibling links for the displayed student.
 *
 * @property-read School $school
 * @property-read Student $student
 */
class Guardians extends Component
{
    #[Locked]
    public string $studentId = '';

    private ?Student $resolvedStudent = null;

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
     * Mount the guardians tab, reusing the parent's loaded Student to avoid duplicate queries.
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
     * Load the student's guardians and sibling links strictly within the current school without sensitive columns.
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
     * Render the guardians tab view.
     */
    public function render(): View
    {
        return view('livewire.students.show.guardians');
    }
}
