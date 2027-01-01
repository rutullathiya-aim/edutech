<?php

namespace App\Actions\Students;

use App\Actions\Students\Concerns\InteractsWithStudentRecords;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class SetPrimaryGuardian
{
    use InteractsWithStudentRecords;

    /**
     * Atomically mark a linked guardian as the student's sole primary contact.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Student|Guardian>
     * @throws ValidationException
     */
    public function handle(User $actor, Student $student, Guardian $guardian): StudentGuardian
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureStudentBelongsToSchool($student, $school->id);

        if ($guardian->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardian->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        return $this->transactionWithBackoff(function () use ($actor, $school, $student, $guardian): StudentGuardian {
            $lockedSchool = $this->lockSchool($school->id);
            $lockedStudent = $this->lockAndAuthorizeStudent($actor, $lockedSchool->id, $student);

            $lockedGuardian = Guardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereKey($guardian->id)
                ->lockForUpdate()
                ->firstOrFail();

            $allLinks = StudentGuardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->where('student_id', $lockedStudent->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $targetLink = $allLinks->firstWhere('guardian_id', $lockedGuardian->id);

            if (! $targetLink instanceof StudentGuardian) {
                throw ValidationException::withMessages([
                    'guardian_id' => __('This guardian is not linked to the student.'),
                ]);
            }

            if ($targetLink->isPrimary()) {
                return $targetLink->load('guardian');
            }

            if ($lockedGuardian->mobile === null) {
                throw ValidationException::withMessages([
                    'guardian_id' => __('The primary guardian must have a mobile number.'),
                ]);
            }

            foreach ($allLinks->where('is_primary', true) as $currentPrimary) {
                $currentPrimary->update(['is_primary' => false]);
            }

            $targetLink->update(['is_primary' => true]);

            return $targetLink->refresh()->load('guardian');
        });
    }
}
