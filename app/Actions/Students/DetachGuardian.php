<?php

namespace App\Actions\Students;

use App\Actions\Guardians\UnlinkGuardianAccount;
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

class DetachGuardian
{
    use InteractsWithStudentRecords;

    public function __construct(
        private UnlinkGuardianAccount $unlinkGuardianAccount = new UnlinkGuardianAccount,
    ) {}

    /**
     * Remove a guardian link from a student while protecting the last guardian, primary contact, and mobile requirement.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School|Student|Guardian>
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Student $student,
        Guardian $guardian,
        ?Guardian $newPrimaryGuardian = null,
    ): void {
        $school = CurrentSchool::getOrFail();

        $this->ensureStudentBelongsToSchool($student, $school->id);

        if ($guardian->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardian->id]);
        }

        if ($newPrimaryGuardian instanceof Guardian && $newPrimaryGuardian->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Guardian::class, [$newPrimaryGuardian->id]);
        }

        $this->authorizeForSchool($actor, $school->id, 'update', $student);

        $this->transactionWithBackoff(function () use ($actor, $school, $student, $guardian, $newPrimaryGuardian): void {
            $lockedSchool = $this->lockSchool($school->id);
            $lockedStudent = $this->lockAndAuthorizeStudent($actor, $lockedSchool->id, $student);

            $guardianIds = [$guardian->id];

            if ($newPrimaryGuardian instanceof Guardian) {
                $guardianIds[] = $newPrimaryGuardian->id;
            }

            $guardianIds = array_values(array_unique($guardianIds));
            sort($guardianIds);

            $lockedGuardians = Guardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereIn('id', $guardianIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedGuardian = $lockedGuardians->get($guardian->id);

            if (! $lockedGuardian instanceof Guardian) {
                throw (new ModelNotFoundException)->setModel(Guardian::class, [$guardian->id]);
            }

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

            if ($allLinks->count() <= 1) {
                throw ValidationException::withMessages([
                    'guardian_id' => __('Cannot remove the student\'s last guardian.'),
                ]);
            }

            $remainingLinks = $allLinks
                ->reject(static fn (StudentGuardian $link): bool => $link->id === $targetLink->id)
                ->values();

            $remainingHasMobile = Guardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->whereIn('id', $remainingLinks->pluck('guardian_id')->all())
                ->whereNotNull('mobile')
                ->exists();

            if (! $remainingHasMobile) {
                throw ValidationException::withMessages([
                    'guardian_id' => __('At least one remaining guardian must have a mobile number.'),
                ]);
            }

            if ($targetLink->isPrimary()) {
                if (! $newPrimaryGuardian instanceof Guardian) {
                    throw ValidationException::withMessages([
                        'new_primary_guardian_id' => __('Choose a new primary guardian before removing the current primary contact.'),
                    ]);
                }

                $lockedReplacementGuardian = $lockedGuardians->get($newPrimaryGuardian->id);

                if (! $lockedReplacementGuardian instanceof Guardian) {
                    throw (new ModelNotFoundException)->setModel(Guardian::class, [$newPrimaryGuardian->id]);
                }

                $replacementLink = $remainingLinks->firstWhere('guardian_id', $lockedReplacementGuardian->id);

                if (! $replacementLink instanceof StudentGuardian) {
                    throw ValidationException::withMessages([
                        'new_primary_guardian_id' => __('The selected primary guardian must already be linked to this student.'),
                    ]);
                }

                if ($lockedReplacementGuardian->mobile === null) {
                    throw ValidationException::withMessages([
                        'new_primary_guardian_id' => __('The replacement primary guardian must have a mobile number.'),
                    ]);
                }

                $targetLink->delete();
                $replacementLink->update(['is_primary' => true]);
            } else {
                $targetLink->delete();
            }

            if (StudentGuardian::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $lockedSchool->id)
                ->where('guardian_id', $lockedGuardian->id)
                ->doesntExist()) {
                $this->unlinkGuardianAccount->unlinkLockedGuardian($actor, $lockedSchool->id, $lockedGuardian);
            }
        });
    }
}
