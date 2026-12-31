<?php

namespace App\Actions\Students;

use App\Concerns\InteractsWithTenantActions;
use App\Exceptions\NoCurrentSchoolException;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;

class SuggestAdmissionNumber
{
    use InteractsWithTenantActions;

    /**
     * Suggest the next sequential admission number for the current school based on its latest admission number or a seed.
     *
     * @throws NoCurrentSchoolException
     * @throws AuthorizationException
     */
    public function handle(User $actor, ?string $seedAdmissionNo = null): ?string
    {
        $school = CurrentSchool::getOrFail();

        $this->authorizeForSchool($actor, $school->id, 'create', Student::class);

        $baseAdmissionNo = $seedAdmissionNo !== null && trim($seedAdmissionNo) !== ''
            ? trim($seedAdmissionNo)
            : Student::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $school->id)
                ->latest('created_at')
                ->latest('id')
                ->value('admission_no');

        if (! is_string($baseAdmissionNo) || trim($baseAdmissionNo) === '') {
            $year = $school->today()->format('Y');

            return $this->nextAvailableCandidate($school->id, "ADM-{$year}-", 1, 4);
        }

        if (preg_match('/^(.*?)(\d+)$/', trim($baseAdmissionNo), $matches) !== 1) {
            if ($seedAdmissionNo !== null) {
                return $this->handle($actor);
            }

            return null;
        }

        $prefix = $matches[1];
        $digits = $matches[2];
        $padWidth = strlen($digits);
        $nextNumber = (int) $digits + 1;

        return $this->nextAvailableCandidate($school->id, $prefix, $nextNumber, $padWidth);
    }

    /**
     * Find the first unused formatted candidate starting from the given number within the school.
     */
    private function nextAvailableCandidate(string $schoolId, string $prefix, int $startNumber, int $padWidth): ?string
    {
        $number = $startNumber;

        for ($attempt = 0; $attempt < 50; $attempt++) {
            $suffix = str_pad((string) $number, $padWidth, '0', STR_PAD_LEFT);
            $candidate = $prefix.$suffix;

            if (strlen($candidate) > 30) {
                return null;
            }

            $exists = Student::query()
                ->withoutGlobalScope(SchoolScope::class)
                ->where('school_id', $schoolId)
                ->where('admission_no', $candidate)
                ->exists();

            if (! $exists) {
                return $candidate;
            }

            $number++;
        }

        return null;
    }
}
