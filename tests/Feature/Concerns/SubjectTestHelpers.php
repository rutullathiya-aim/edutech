<?php

use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;

if (! function_exists('setupUserWithSubjectRole')) {
    /**
     * Create a user with an active membership and the given school role inside the school.
     */
    function setupUserWithSubjectRole(School $school, SchoolRole $role, ?User $existingUser = null): User
    {
        test()->seed(PermissionSeeder::class);

        $user = $existingUser ?? User::factory()->create();

        Membership::factory()->active()->for($user)->for($school)->create();

        setPermissionsTeamId($school->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $user->assignRole($role->value);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        setPermissionsTeamId(null);

        return $user;
    }
}

if (! function_exists('actInSchoolForSubjects')) {
    /**
     * Enter a school's authorization context for subject component testing.
     */
    function actInSchoolForSubjects(User $user, School $school): void
    {
        test()->actingAs($user);
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }
}

if (! function_exists('actInSchoolForCurriculum')) {
    /**
     * Enter a school's authorization context for curriculum component testing.
     */
    function actInSchoolForCurriculum(User $user, School $school): void
    {
        test()->actingAs($user);
        CurrentSchool::set($school);
        setPermissionsTeamId($school->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }
}
