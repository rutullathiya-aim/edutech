<?php

namespace App\Queries;

use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Support\TenantPermissions;
use Illuminate\Database\Eloquent\Collection;

/**
 * The staff who can be picked as a class teacher or subject teacher: active staff members, teachers first.
 */
class TeacherCandidatesQuery
{
    /**
     * Load the school's active staff memberships with their user and school role, teachers first, then by name.
     *
     * @return Collection<int, Membership>
     */
    public function forSchool(string $schoolId): Collection
    {
        $guardName = (string) config('auth.defaults.guard', 'web');

        return TenantPermissions::runForTeamId($schoolId, static fn (): Collection => Membership::query()
            ->where('school_id', $schoolId)
            ->effectivelyActiveStaff()
            ->withSchoolRole(SchoolRole::staffCases(), $schoolId)
            ->with([
                'user:id,name',
                'user.roles' => static function ($query) use ($schoolId, $guardName): void {
                    $query->where('roles.guard_name', $guardName)
                        ->wherePivot('school_id', $schoolId)
                        ->where(static function ($roleScope) use ($schoolId): void {
                            $roleScope->whereNull('roles.school_id')
                                ->orWhere('roles.school_id', $schoolId);
                        });
                },
                'staffProfile:id,school_id,membership_id,status',
            ])
            ->get()
            ->sortBy(static function (Membership $membership): string {
                $priority = $membership->staffRole() === SchoolRole::Teacher ? '0' : '1';
                $name = strtolower($membership->user->name ?? '');

                return "{$priority}|{$name}";
            })
            ->values());
    }

    /**
     * Map each candidate's user ID to their translated school role label, shown beside their name in pickers.
     *
     * @param  Collection<int, Membership>  $candidates
     * @return array<string, string|null>
     */
    public function roleLabels(Collection $candidates, string $schoolId): array
    {
        return TenantPermissions::runForTeamId($schoolId, static function () use ($candidates): array {
            $labels = [];

            foreach ($candidates as $candidate) {
                $labels[$candidate->user_id] = $candidate->staffRole()?->label();
            }

            return $labels;
        });
    }
}
