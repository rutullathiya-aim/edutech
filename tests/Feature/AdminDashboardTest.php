<?php

use App\Enums\SchoolRole;
use App\Livewire\Dashboards\Admin;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

/**
 * Create an active member of the school holding the given roles there.
 *
 * @param  list<SchoolRole>  $roles
 */
function memberWithRoles(School $school, array $roles, ?User $existingUser = null): User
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

it('opens for the school owner and admins', function (SchoolRole $role) {
    $school = School::factory()->active()->create();
    $user = memberWithRoles($school, [$role]);

    CurrentSchool::set($school);

    Livewire::actingAs($user)
        ->test(Admin::class)
        ->assertOk()
        ->assertSeeHtml('data-test="admin-dashboard"');
})->with([
    'owner' => SchoolRole::Owner,
    'admin' => SchoolRole::Admin,
]);

it('refuses members who do not run the school', function (array $roles) {
    $school = School::factory()->active()->create();
    $user = memberWithRoles($school, $roles);

    CurrentSchool::set($school);

    Livewire::actingAs($user)
        ->test(Admin::class)
        ->assertForbidden();
})->with([
    'accountant' => [[SchoolRole::Accountant]],
    'teacher' => [[SchoolRole::Teacher]],
    'parent' => [[SchoolRole::Parent]],
    'student' => [[SchoolRole::Student]],
    'accountant and teacher' => [[SchoolRole::Accountant, SchoolRole::Teacher]],
    'no role' => [[]],
]);

it('refuses an owner of another school', function () {
    $currentSchool = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();

    $user = memberWithRoles($otherSchool, [SchoolRole::Owner]);
    memberWithRoles($currentSchool, [SchoolRole::Teacher], $user);

    CurrentSchool::set($currentSchool);

    Livewire::actingAs($user)
        ->test(Admin::class)
        ->assertForbidden();
});

it('refuses the next request once the admin role is removed', function () {
    $school = School::factory()->active()->create();
    $user = memberWithRoles($school, [SchoolRole::Admin]);

    CurrentSchool::set($school);

    $component = Livewire::actingAs($user)
        ->test(Admin::class)
        ->assertOk();

    setPermissionsTeamId($school->id);
    $user->removeRole(SchoolRole::Admin->value);
    $user->unsetRelation('roles');
    setPermissionsTeamId(null);

    $component->call('$refresh')->assertForbidden();
});

it('sends a user whose highest role is Owner or Admin to the admin dashboard', function (array $roles) {
    $school = School::factory()->active()->create();
    $user = memberWithRoles($school, $roles);

    $response = $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSeeLivewire(Admin::class)
        ->assertSee('data-test="admin-dashboard"', false);

    expect(substr_count((string) $response->getContent(), 'data-test="school-header"'))->toBe(1);
})->with([
    'owner' => [[SchoolRole::Owner]],
    'admin' => [[SchoolRole::Admin]],
    'owner who also teaches' => [[SchoolRole::Teacher, SchoolRole::Owner]],
    'admin who is also a parent' => [[SchoolRole::Parent, SchoolRole::Admin]],
]);

it('keeps a user whose highest role is below Admin off the admin dashboard', function (array $roles) {
    $school = School::factory()->active()->create();
    $user = memberWithRoles($school, $roles);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertDontSeeLivewire(Admin::class)
        ->assertSee('data-test="school-header"', false);
})->with([
    'accountant' => [[SchoolRole::Accountant]],
    'teacher' => [[SchoolRole::Teacher]],
    'parent' => [[SchoolRole::Parent]],
    'student' => [[SchoolRole::Student]],
    'no role' => [[]],
    'accountant who also teaches' => [[SchoolRole::Teacher, SchoolRole::Accountant]],
    'teacher who is also a parent' => [[SchoolRole::Parent, SchoolRole::Teacher]],
]);

it('picks the dashboard from the roles held in the school being viewed', function () {
    $teachingSchool = School::factory()->active()->create();
    $ownedSchool = School::factory()->active()->create();

    $user = memberWithRoles($teachingSchool, [SchoolRole::Teacher]);
    memberWithRoles($ownedSchool, [SchoolRole::Owner], $user);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $teachingSchool->id]))
        ->assertOk()
        ->assertDontSeeLivewire(Admin::class);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $ownedSchool->id]))
        ->assertOk()
        ->assertSeeLivewire(Admin::class);

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $teachingSchool->id]))
        ->assertOk()
        ->assertDontSeeLivewire(Admin::class);
});

it('looks up the user\'s roles only once when showing the admin dashboard', function () {
    $school = School::factory()->active()->create();
    $owner = memberWithRoles($school, [SchoolRole::Owner]);

    $this->actingAs($owner)->get(route('dashboard', ['school' => $school->id]))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($owner)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSeeLivewire(Admin::class);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $roleQueries = array_filter(
        $queries,
        static fn (array $entry): bool => preg_match('/^select\s+["`]?roles["`]?\.\*/i', $entry['query']) === 1,
    );

    expect($roleQueries)->toHaveCount(1);
});

/**
 * Give the member a staff profile in the school, active unless disabled roles are given.
 *
 * @param  list<string>|null  $disabledRoles
 */
function giveStaffProfile(User $user, School $school, ?array $disabledRoles = null): void
{
    $membership = Membership::query()->where('user_id', $user->id)->where('school_id', $school->id)->sole();
    $factory = StaffProfile::factory()->for($school)->for($membership);

    ($disabledRoles === null ? $factory->active() : $factory->disabled($disabledRoles))->create();
}

it('shows the real counts of students enrolled this year, active teachers, and active staff of the school being viewed', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    $owner = memberWithRoles($school, [SchoolRole::Owner]);

    foreach ([[SchoolRole::Teacher], [SchoolRole::Teacher], [SchoolRole::Accountant]] as $roles) {
        giveStaffProfile(memberWithRoles($school, $roles), $school);
    }

    giveStaffProfile(memberWithRoles($school, []), $school, ['Teacher']);
    giveStaffProfile(memberWithRoles($otherSchool, [SchoolRole::Teacher]), $otherSchool);

    CurrentSchool::set($school);
    $currentYear = AcademicYear::factory()->for($school)->current()->create(['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31']);
    $lastYear = AcademicYear::factory()->for($school)->create(['name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false]);
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($currentYear)->for($schoolClass)->create(['name' => 'A']);
    $lastYearSection = Section::factory()->for($school)->for($lastYear)->for($schoolClass)->create(['name' => 'A']);
    Enrollment::factory()->count(2)->forSection($section)->create();
    Enrollment::factory()->forSection($lastYearSection)->create(['enrolled_on' => '2025-04-01']);
    CurrentSchool::forget();

    CurrentSchool::set($otherSchool);
    $otherYear = AcademicYear::factory()->for($otherSchool)->current()->create();
    $otherSection = Section::factory()->for($otherSchool)->for($otherYear)->for(SchoolClass::factory()->for($otherSchool))->create(['name' => 'A']);
    Enrollment::factory()->count(3)->forSection($otherSection)->create();
    CurrentSchool::forget();

    $this->actingAs($owner)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('data-test="stat-total-students">2</div>', false)
        ->assertSee('data-test="stat-total-teachers">2</div>', false)
        ->assertSee('data-test="stat-total-staff">3</div>', false)
        ->assertSee(route('staff.index', ['school' => $school->id, 'role' => 'Teacher', 'status' => 'active']))
        ->assertDontSee('1,248');
});
