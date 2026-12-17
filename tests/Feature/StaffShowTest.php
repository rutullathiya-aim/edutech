<?php

use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Enums\IndianState;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Staff\Index as StaffIndex;
use App\Livewire\Staff\Show\Index as StaffShow;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Create a user with an active or disabled membership and school role inside a school.
 *
 * @param  array<string, mixed>  $userAttributes
 * @param  array<string, mixed>  $membershipAttributes
 * @return array{user: User, membership: Membership}
 */
function createStaffShowMember(
    School $school,
    SchoolRole $role,
    MembershipStatus $status = MembershipStatus::Active,
    array $userAttributes = [],
    array $membershipAttributes = [],
): array {
    test()->seed(PermissionSeeder::class);

    $user = User::factory()->create($userAttributes);

    $membershipFactory = $status === MembershipStatus::Disabled
        ? Membership::factory()->disabled()
        : Membership::factory()->active();

    $membership = $membershipFactory
        ->for($school)
        ->for($user)
        ->create($membershipAttributes);

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return [
        'user' => $user,
        'membership' => $membership->fresh(),
    ];
}

/**
 * Authenticate the actor and initialize tenant permission context for StaffShow tests.
 */
function actInSchoolForStaffShow(User $actor, School $school): void
{
    test()->actingAs($actor);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $actor->unsetRelation('roles')->unsetRelation('permissions');
}

it('renders the staff details page with overview details and profile link from directory', function () {
    Storage::fake('public');

    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['user' => $teacherUser, 'membership' => $teacherMembership] = createStaffShowMember(
        $school,
        SchoolRole::Teacher,
        userAttributes: [
            'name' => 'Priya Mehta',
            'email' => 'priya.mehta@school.in',
            'mobile' => '+919876543210',
            'gender' => Gender::Female,
            'date_of_birth' => '1990-08-12',
            'blood_group' => BloodGroup::OPos,
            'address_line' => 'B-302, Lotus Residency',
            'city' => 'Noida',
            'state' => IndianState::UttarPradesh,
            'pincode' => '201309',
        ],
        membershipAttributes: [
            'staff_code' => 'STF-0008',
            'joined_at' => '2023-04-15 09:00:00',
        ],
    );

    actInSchoolForStaffShow($owner, $school);

    $this->get(route('staff.index', $school))
        ->assertOk()
        ->assertSeeHtml('href="'.route('staff.show', ['school' => $school->id, 'membership' => $teacherMembership->id]).'"');

    $this->get(route('staff.show', ['school' => $school->id, 'membership' => $teacherMembership->id]))
        ->assertOk()
        ->assertSee('Priya Mehta')
        ->assertSee('STF-0008')
        ->assertSee('Female')
        ->assertSee('12/08/1990')
        ->assertSee('O+')
        ->assertSee('B-302, Lotus Residency, Noida, Uttar Pradesh, 201309')
        ->assertSee('Students')
        ->assertSee('Attendance')
        ->assertSeeHtml('data-test="staff-tab-overview"')
        ->assertSeeHtml('data-test="staff-tab-role-access"')
        ->assertSeeHtml('data-test="staff-tab-assigned-classes"')
        ->assertSeeHtml('data-test="staff-tab-attendance"')
        ->assertSeeHtml('data-test="staff-tab-documents"')
        ->assertSeeHtml('data-test="staff-tab-activity-log"');

    expect($teacherUser->fresh()->avatarUrl())->toBeNull();
});

it('auto-generates sequential staff codes per school when memberships are created', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['membership' => $firstA] = createStaffShowMember($schoolA, SchoolRole::Owner);
    ['membership' => $secondA] = createStaffShowMember($schoolA, SchoolRole::Teacher);
    ['membership' => $firstB] = createStaffShowMember($schoolB, SchoolRole::Owner);

    expect($firstA->staff_code)->toBe('STF-0001')
        ->and($secondA->staff_code)->toBe('STF-0002')
        ->and($firstB->staff_code)->toBe('STF-0001');
});

it('enforces tenant isolation and permissions on the staff details route', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $ownerA] = createStaffShowMember($schoolA, SchoolRole::Owner);
    ['membership' => $memberB] = createStaffShowMember($schoolB, SchoolRole::Teacher);
    ['user' => $parent] = createStaffShowMember($schoolA, SchoolRole::Parent);
    ['membership' => $targetA] = createStaffShowMember($schoolA, SchoolRole::Teacher);

    $this->get(route('staff.show', ['school' => $schoolA->id, 'membership' => $targetA->id]))
        ->assertRedirect(route('login'));

    actInSchoolForStaffShow($parent, $schoolA);
    $this->get(route('staff.show', ['school' => $schoolA->id, 'membership' => $targetA->id]))
        ->assertForbidden();

    actInSchoolForStaffShow($ownerA, $schoolA);
    $this->get(route('staff.show', ['school' => $schoolA->id, 'membership' => $memberB->id]))
        ->assertForbidden();
});

it('switches between Overview and dummy placeholder tabs cleanly', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacherMembership] = createStaffShowMember($school, SchoolRole::Teacher);

    actInSchoolForStaffShow($owner, $school);

    Livewire::test(StaffShow::class, ['membership' => $teacherMembership])
        ->assertSet('activeTab', 'overview')
        ->assertSeeHtml('data-test="staff-tab-panel-overview"')
        ->call('setTab', 'role-access')
        ->assertSet('activeTab', 'role-access')
        ->assertSeeHtml('data-test="staff-tab-panel-role-access"')
        ->assertSee('This section will be available in a future update.')
        ->call('setTab', 'documents')
        ->assertSet('activeTab', 'documents')
        ->assertSeeHtml('data-test="staff-tab-panel-documents"')
        ->call('setTab', 'invalid-tab')
        ->assertSet('activeTab', 'overview');
});

it('updates school-owned employment fields from staff details and validates uniqueness of staff code', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacherA] = createStaffShowMember($school, SchoolRole::Teacher, membershipAttributes: ['staff_code' => 'STF-0010']);
    ['membership' => $teacherB] = createStaffShowMember($school, SchoolRole::Teacher, membershipAttributes: ['staff_code' => 'STF-0020']);

    actInSchoolForStaffShow($owner, $school);

    Livewire::test(StaffShow::class, ['membership' => $teacherB])
        ->call('openEditModal', $teacherB->id)
        ->set('form.staff_code', 'STF-0010')
        ->set('form.joined_at', '2024-06-10')
        ->call('save')
        ->assertHasErrors(['form.staff_code'])
        ->assertSee('The staff ID has already been taken.');

    expect($teacherB->fresh()->staff_code)->toBe('STF-0020');

    Livewire::test(StaffShow::class, ['membership' => $teacherB])
        ->call('openEditModal', $teacherB->id)
        ->set('form.role', SchoolRole::Accountant->value)
        ->set('form.staff_code', 'STF-0099')
        ->set('form.joined_at', '2024-06-10')
        ->call('save')
        ->assertHasNoErrors();

    $teacherB->refresh();

    expect($teacherB->staff_code)->toBe('STF-0099')
        ->and($teacherB->joined_at->timezone(IndianDate::TIMEZONE)->toDateString())->toBe('2024-06-10')
        ->and($teacherB->staffRole())->toBe(SchoolRole::Accountant)
        ->and($teacherA->fresh()->staff_code)->toBe('STF-0010');

    Livewire::test(StaffShow::class, ['membership' => $teacherB])
        ->call('openEditModal', $teacherB->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($teacherB->fresh()->isDisabled())->toBeTrue();

    Livewire::test(StaffShow::class, ['membership' => $teacherB])
        ->call('openEditModal', $teacherB->id)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($teacherB->fresh()->isActive())->toBeTrue();
});

it('allows searching staff directory by staff code and renders profile avatar urls', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner, membershipAttributes: ['staff_code' => 'STF-0001']);
    ['membership' => $teacher] = createStaffShowMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Karan Joshi'], membershipAttributes: ['staff_code' => 'STF-0777']);

    actInSchoolForStaffShow($owner, $school);

    Livewire::test(StaffIndex::class)
        ->set('search', 'STF-0777')
        ->assertSee('Karan Joshi')
        ->assertDontSee($owner->name);

    expect($teacher->user->avatarUrl())->toBeNull();
});

it('records user last_login_at when a Login event fires', function () {
    $user = User::factory()->create(['last_login_at' => null]);

    Event::dispatch(new Login('web', $user, false));

    expect($user->fresh()->last_login_at)->not->toBeNull();
});
