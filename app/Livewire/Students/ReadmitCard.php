<?php

namespace App\Livewire\Students;

use App\Actions\Students\Data\ReadmitStudentResult;
use App\Actions\Students\ReadmitStudent;
use App\Enums\EnrollmentStatus;
use App\Enums\FeeSyncOutcome;
use App\Livewire\Students\Concerns\InteractsWithStudentScreens;
use App\Models\AcademicYear;
use App\Models\Enrollment;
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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Re-admission card on the edit page of a student who has left: reinstate them in the year they left, or re-admit them into a later year.
 *
 * @property-read School $school
 * @property-read Student $student
 * @property-read Enrollment|null $reinstatableEnrollment
 * @property-read Collection<int, AcademicYear> $readmitYears
 * @property-read Collection<int, SchoolClass> $activeClasses
 * @property-read Collection<int, Section> $sections
 */
class ReadmitCard extends Component
{
    use InteractsWithStudentScreens;

    /**
     * Placement fields the re-admission form shows errors for.
     *
     * @var list<string>
     */
    private const array PLACEMENT_FIELDS = ['academic_year_id', 'class_id', 'section_id', 'roll_number', 'enrolled_on'];

    #[Locked]
    public string $studentId = '';

    /** Target academic year ULID. Not locked because it is bound with wire:model.live. */
    public mixed $academic_year_id = '';

    /** Target class ULID. Not locked because it is bound with wire:model.live. */
    public mixed $class_id = '';

    /** Target section ULID. Not locked because it is bound with wire:model. */
    public mixed $section_id = '';

    /** Optional roll number. Not locked because it is bound with wire:model. */
    public mixed $roll_number = '';

    /** Re-joining date (Y-m-d). Not locked because it is bound with wire:model. */
    public mixed $enrolled_on = '';

    /** Whether one-time heads such as the admission fee are billed again. Not locked because it is bound with wire:model. */
    public mixed $is_new_admission = true;

    /**
     * Re-authorize student editing on every Livewire request once bound.
     */
    public function boot(): void
    {
        if ($this->studentId !== '') {
            $this->authorize('update', $this->student);
        }
    }

    /**
     * Bind the card to the student and default the form to the first year they can be re-admitted into.
     */
    public function mount(string $studentId): void
    {
        $this->studentId = $studentId;
        $this->authorize('update', $this->student);

        $this->enrolled_on = $this->school->today()->toDateString();
        $this->academic_year_id = $this->readmitYears->first()->id ?? '';
    }

    /**
     * Clear the section when the academic year changes.
     */
    public function updatedAcademicYearId(): void
    {
        $this->section_id = '';
        unset($this->sections);
    }

    /**
     * Clear the section when the class changes.
     */
    public function updatedClassId(): void
    {
        $this->section_id = '';
        unset($this->sections);
    }

    /**
     * Reopen the enrollment the student left during a year that is still open.
     */
    public function reinstate(ReadmitStudent $readmitStudent): void
    {
        $enrollment = $this->reinstatableEnrollment;

        if (! $enrollment instanceof Enrollment) {
            Flux::toast(variant: 'danger', text: __('This student has no enrollment to reinstate.'));

            return;
        }

        try {
            $result = $readmitStudent->reinstate($this->actor(), $enrollment);
        } catch (AuthorizationException) {
            Flux::toast(variant: 'danger', text: __('You no longer have permission to change this student.'));

            return;
        } catch (ModelNotFoundException|ValidationException $exception) {
            unset($this->reinstatableEnrollment, $this->readmitYears);
            Flux::toast(variant: 'danger', text: $exception instanceof ValidationException
                ? $exception->validator->errors()->first()
                : __('This enrollment changed in another session. Reload the page and try again.'));

            return;
        }

        $this->finish($result);
    }

    /**
     * Re-admit the student into a later academic year with a new enrollment.
     */
    public function readmit(ReadmitStudent $readmitStudent): void
    {
        $this->resetValidation();

        try {
            $result = $readmitStudent->handle($this->actor(), $this->student, [
                'academic_year_id' => is_string($this->academic_year_id) ? $this->academic_year_id : '',
                'class_id' => is_string($this->class_id) ? $this->class_id : '',
                'section_id' => is_string($this->section_id) ? $this->section_id : '',
                'roll_number' => $this->roll_number,
                'enrolled_on' => is_string($this->enrolled_on) ? $this->enrolled_on : '',
                'is_new_admission' => (bool) filter_var($this->is_new_admission, FILTER_VALIDATE_BOOLEAN),
            ]);
        } catch (AuthorizationException) {
            Flux::toast(variant: 'danger', text: __('You no longer have permission to change this student.'));

            return;
        } catch (ModelNotFoundException) {
            Flux::toast(variant: 'danger', text: __('That section changed in another session. Choose it again.'));

            return;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            foreach (Arr::only($errors, self::PLACEMENT_FIELDS) as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            $other = Arr::except($errors, self::PLACEMENT_FIELDS);

            if ($other !== []) {
                unset($this->reinstatableEnrollment, $this->readmitYears);
                Flux::toast(variant: 'danger', text: (string) Arr::first(Arr::flatten($other)));
            }

            return;
        }

        $this->finish($result);
    }

    /**
     * Load the student with only the columns the card needs.
     */
    #[Computed]
    public function student(): Student
    {
        return Student::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->select(['id', 'school_id', 'name', 'status'])
            ->findOrFail($this->studentId);
    }

    /**
     * Get the enrollment the student left in an academic year that is still open, which can be reinstated.
     */
    #[Computed]
    public function reinstatableEnrollment(): ?Enrollment
    {
        return Enrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('student_id', $this->studentId)
            ->where('status', EnrollmentStatus::Left)
            ->whereHas('academicYear', static fn ($query) => $query->withoutGlobalScope(SchoolScope::class)->whereNull('closed_at'))
            ->with([
                'academicYear:id,school_id,name,starts_on',
                'section:id,school_id,class_id,academic_year_id,name',
                'section.schoolClass:id,school_id,name',
            ])
            ->get()
            ->sortByDesc(static fn (Enrollment $enrollment): string => $enrollment->academicYear->starts_on->toDateString())
            ->first();
    }

    /**
     * Get the open academic years the student can be re-admitted into: no enrollment there yet, and ending after they last left.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function readmitYears(): Collection
    {
        $enrollments = Enrollment::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('student_id', $this->studentId)
            ->get(['id', 'school_id', 'academic_year_id', 'left_on']);

        $enrolledYearIds = $enrollments->pluck('academic_year_id')->all();
        $lastLeftOn = null;

        foreach ($enrollments as $enrollment) {
            $leftOn = $enrollment->left_on?->toDateString();

            if ($leftOn !== null && ($lastLeftOn === null || $leftOn > $lastLeftOn)) {
                $lastLeftOn = $leftOn;
            }
        }

        return AcademicYear::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->whereNull('closed_at')
            ->whereNotIn('id', $enrolledYearIds)
            ->when($lastLeftOn !== null, static fn ($query) => $query->where('ends_on', '>', $lastLeftOn))
            ->orderBy('starts_on')
            ->get(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'closed_at']);
    }

    /**
     * Get the sections of the chosen year and class.
     *
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        $yearId = is_string($this->academic_year_id) ? trim($this->academic_year_id) : '';
        $classId = is_string($this->class_id) ? trim($this->class_id) : '';

        if (! Str::isUlid($yearId) || ! Str::isUlid($classId)) {
            return new Collection;
        }

        return Section::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $yearId)
            ->where('class_id', $classId)
            ->orderBy('name')
            ->get(['id', 'school_id', 'academic_year_id', 'class_id', 'name']);
    }

    /**
     * Render the re-admission card.
     */
    public function render(): View
    {
        return view('livewire.students.readmit-card');
    }

    /**
     * Announce the outcome and reload the edit page, whose placement now shows the active enrollment.
     */
    private function finish(ReadmitStudentResult $result): void
    {
        [$variant, $message] = match (true) {
            $result->feeSync->outcome === FeeSyncOutcome::Failed => ['danger', $result->reinstated
                ? __("Student reinstated, but the fee sync failed and was logged. Sync this student's charges from the Fees tab.")
                : __("Student re-admitted, but the fee sync failed and was logged. Sync this student's charges from the Fees tab.")],
            $result->feeSync->outcome === FeeSyncOutcome::NotSetUp => ['warning', $result->reinstated
                ? __('Student reinstated. No fee structure is set up for this class, so no charges changed.')
                : __('Student re-admitted. No fee structure is set up for this class yet, so no fees were billed.')],
            $result->reinstated => ['success', __('Student reinstated. The charges cancelled when they left were restored; cancel any for the time they were away if your school does not charge for it.')],
            default => ['success', __('Student re-admitted and fees billed.')],
        };

        Flux::toast(variant: $variant, text: $message);

        $this->redirect(
            route('students.edit', ['school' => $this->school->id, 'student' => $this->studentId]),
            navigate: true,
        );
    }

    /**
     * Resolve the signed-in user or abort when the session has no user.
     */
    private function actor(): User
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        return $actor;
    }
}
