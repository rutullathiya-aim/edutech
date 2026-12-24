<?php

use App\Enums\SchoolRole;
use App\Livewire\Dashboards\Accountant;
use App\Livewire\Dashboards\Admin;
use App\Livewire\Dashboards\General;
use App\Livewire\Dashboards\Guardian;
use App\Livewire\Dashboards\Student as StudentDashboard;
use App\Livewire\Dashboards\Teacher;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

/**
 * Create an active member of the school holding the given roles there.
 *
 * @param  list<SchoolRole>  $roles
 */
function memberHoldingRoles(School $school, array $roles, ?User $existingUser = null): User
{
    $user = $existingUser ?? User::factory()->create();

    Membership::factory()->active()->for($user)->for($school)->create();

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles');

    foreach ($roles as $role) {
        $user->assignRole($role->value);
    }

    $user->unsetRelation('roles');
    setPermissionsTeamId(null);

    return $user;
}

it('sends each user whose highest role is below Admin to their own dashboard', function (array $roles, string $expectedDashboard) {
    $school = School::factory()->active()->create();
    $user = memberHoldingRoles($school, $roles);

    $response = $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSeeLivewire($expectedDashboard)
        ->assertSeeLivewire(General::class);

    foreach ([Admin::class, Accountant::class, Teacher::class, Guardian::class, StudentDashboard::class] as $otherDashboard) {
        if ($otherDashboard !== $expectedDashboard) {
            $response->assertDontSeeLivewire($otherDashboard);
        }
    }
})->with([
    'accountant' => [[SchoolRole::Accountant], Accountant::class],
    'teacher' => [[SchoolRole::Teacher], Teacher::class],
    'parent' => [[SchoolRole::Parent], Guardian::class],
    'student' => [[SchoolRole::Student], StudentDashboard::class],
    'no school role' => [[], General::class],
    'accountant who also teaches' => [[SchoolRole::Teacher, SchoolRole::Accountant], Accountant::class],
    'teacher who is also a parent' => [[SchoolRole::Parent, SchoolRole::Teacher], Teacher::class],
]);

it('opens each role dashboard only for users who hold that role', function (string $dashboard, SchoolRole $allowedRole, SchoolRole $refusedRole) {
    $school = School::factory()->active()->create();
    $allowedUser = memberHoldingRoles($school, [$allowedRole]);
    $refusedUser = memberHoldingRoles($school, [$refusedRole]);
    $memberWithoutRole = memberHoldingRoles($school, []);

    CurrentSchool::set($school);

    Livewire::actingAs($allowedUser)->test($dashboard)->assertOk();
    Livewire::actingAs($refusedUser)->test($dashboard)->assertForbidden();
    Livewire::actingAs($memberWithoutRole)->test($dashboard)->assertForbidden();
})->with([
    'accountant dashboard' => [Accountant::class, SchoolRole::Accountant, SchoolRole::Teacher],
    'teacher dashboard' => [Teacher::class, SchoolRole::Teacher, SchoolRole::Accountant],
    'parent dashboard' => [Guardian::class, SchoolRole::Parent, SchoolRole::Student],
    'student dashboard' => [StudentDashboard::class, SchoolRole::Student, SchoolRole::Parent],
]);

it('refuses a role dashboard to someone who holds that role only in another school', function (string $dashboard, SchoolRole $role) {
    $currentSchool = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $user = memberHoldingRoles($otherSchool, [$role]);
    memberHoldingRoles($currentSchool, [], $user);

    CurrentSchool::set($currentSchool);

    Livewire::actingAs($user)->test($dashboard)->assertForbidden();
})->with([
    'accountant dashboard' => [Accountant::class, SchoolRole::Accountant],
    'teacher dashboard' => [Teacher::class, SchoolRole::Teacher],
    'parent dashboard' => [Guardian::class, SchoolRole::Parent],
    'student dashboard' => [StudentDashboard::class, SchoolRole::Student],
]);

it('opens the family portal route only for users holding the Parent role in the current school', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $parent = memberHoldingRoles($school, [SchoolRole::Parent]);
    $teacherParent = memberHoldingRoles($school, [SchoolRole::Teacher, SchoolRole::Parent]);
    $teacherOnly = memberHoldingRoles($school, [SchoolRole::Teacher]);
    $crossSchoolParent = memberHoldingRoles($otherSchool, [SchoolRole::Parent]);
    memberHoldingRoles($school, [SchoolRole::Teacher], $crossSchoolParent);

    $this->actingAs($parent)
        ->get(route('parent.portal', ['school' => $school->id]))
        ->assertOk()
        ->assertSeeLivewire(Guardian::class);

    $this->actingAs($teacherParent)
        ->get(route('parent.portal', ['school' => $school->id]))
        ->assertOk()
        ->assertSeeLivewire(Guardian::class)
        ->assertDontSeeLivewire(General::class);

    $this->actingAs($teacherOnly)
        ->get(route('parent.portal', ['school' => $school->id]))
        ->assertForbidden();

    $this->actingAs($crossSchoolParent)
        ->get(route('parent.portal', ['school' => $school->id]))
        ->assertForbidden();
});
