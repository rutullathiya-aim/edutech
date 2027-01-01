<?php

use App\Actions\Staff\UpdateStaff;
use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Enums\IndianState;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\StaffTab;
use App\Livewire\Staff\Index as StaffIndex;
use App\Livewire\Staff\Show\Index as StaffShow;
use App\Livewire\Staff\Show\Overview as StaffOverview;
use App\Livewire\Staff\StaffFormModal;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Policies\MembershipPolicy;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Create a user with an active or disabled membership, optional staff profile, and school role inside a school.
 *
 * @param  array<string, mixed>  $userAttributes
 * @param  array<string, mixed>  $membershipAttributes
 * @param  array<string, mixed>  $staffProfileAttributes
 * @return array{user: User, membership: Membership}
 */
function createStaffShowMember(
    School $school,
    SchoolRole $role,
    MembershipStatus $status = MembershipStatus::Active,
    array $userAttributes = [],
    array $membershipAttributes = [],
    array $staffProfileAttributes = [],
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

    if ($role->isStaff()) {
        $profileFactory = $status === MembershipStatus::Disabled
            ? StaffProfile::factory()->disabled([$role->value])
            : StaffProfile::factory()->active();

        $profileFactory
            ->for($school)
            ->for($membership)
            ->create($staffProfileAttributes);
    }

    if ($status === MembershipStatus::Active || ! $role->isStaff()) {
        setPermissionsTeamId($school->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $user->assignRole($role->value);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        setPermissionsTeamId(null);
    }

    return [
        'user' => $user,
        'membership' => $membership->fresh('staffProfile'),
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
        staffProfileAttributes: [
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
        ->assertSeeHtml('data-test="staff-tab-panel-overview"');

    expect($teacherUser->fresh()->avatarUrl())->toBeNull();
});

it('auto-generates sequential staff codes per school when staff profiles are created', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['membership' => $firstA] = createStaffShowMember($schoolA, SchoolRole::Owner);
    ['membership' => $secondA] = createStaffShowMember($schoolA, SchoolRole::Teacher);
    ['membership' => $parentA] = createStaffShowMember($schoolA, SchoolRole::Parent);
    ['membership' => $firstB] = createStaffShowMember($schoolB, SchoolRole::Owner);

    expect($firstA->staffProfile?->staff_code)->toBe('STF-0001')
        ->and($secondA->staffProfile?->staff_code)->toBe('STF-0002')
        ->and($parentA->staffProfile)->toBeNull()
        ->and($firstB->staffProfile?->staff_code)->toBe('STF-0001');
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
        ->assertNotFound();
});

it('shows every staff tab with Overview first, and opens a coming-soon panel for tabs not built yet', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacherMembership] = createStaffShowMember($school, SchoolRole::Teacher);

    actInSchoolForStaffShow($owner, $school);

    $component = Livewire::test(StaffShow::class, ['membership' => $teacherMembership])
        ->assertSet('activeTab', 'overview')
        ->assertSeeHtml('data-test="staff-tab-panel-overview"')
        ->assertSeeInOrder(['Overview', 'Role &amp; Access', 'Assigned Classes', 'Attendance', 'Documents', 'Activity Log'], false);

    foreach (StaffTab::cases() as $tab) {
        $component->assertSeeHtml('data-test="staff-tab-'.$tab->value.'"');
    }

    $component->call('setTab', 'documents')
        ->assertSet('activeTab', 'documents')
        ->assertSeeHtml('data-test="staff-tab-panel-documents"')
        ->assertSeeHtml('data-test="staff-tab-coming-soon"')
        ->assertDontSeeHtml('data-test="staff-tab-panel-overview"')
        ->call('setTab', 'invalid-tab')
        ->assertSet('activeTab', 'overview')
        ->assertSeeHtml('data-test="staff-tab-panel-overview"');

    Livewire::withQueryParams(['tab' => 'role-access'])
        ->test(StaffShow::class, ['membership' => $teacherMembership])
        ->assertSet('activeTab', 'role-access')
        ->assertSeeHtml('data-test="staff-tab-panel-role-access"');
});

it('runs the overview tab as its own component that checks access and refreshes after the staff record changes', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['user' => $parent] = createStaffShowMember($school, SchoolRole::Parent);
    ['membership' => $teacherMembership] = createStaffShowMember($school, SchoolRole::Teacher, staffProfileAttributes: ['qualification' => 'B.Ed.']);
    ['membership' => $otherSchoolTeacher] = createStaffShowMember($otherSchool, SchoolRole::Teacher);

    actInSchoolForStaffShow($owner, $school);

    $overview = Livewire::test(StaffOverview::class, ['membership' => $teacherMembership])
        ->assertSeeHtml('data-test="staff-tab-panel-overview"')
        ->assertSee('B.Ed.');

    StaffProfile::query()->where('membership_id', $teacherMembership->id)->update(['qualification' => 'M.Ed.']);

    $overview->dispatch(StaffFormModal::STAFF_CHANGED_EVENT)
        ->assertSee('M.Ed.')
        ->assertDontSee('B.Ed.');

    Livewire::test(StaffOverview::class, ['membership' => $otherSchoolTeacher])->assertNotFound();

    actInSchoolForStaffShow($parent, $school);

    Livewire::test(StaffOverview::class, ['membership' => $teacherMembership])->assertForbidden();
});

it('mounts the staff modal on the detail page and opens it for the viewed membership', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacher] = createStaffShowMember($school, SchoolRole::Teacher);

    actInSchoolForStaffShow($owner, $school);

    Livewire::test(StaffShow::class, ['membership' => $teacher])
        ->assertSeeHtml('wire:click="$dispatch(\''.StaffFormModal::OPEN_EDIT_EVENT.'\', { membershipId: \''.$teacher->id.'\' })"')
        ->assertSeeHtml('data-test="staff-form-modal"');
});

it('renders the overview tab partial cleanly on staff.show and rejects non-staff memberships with 404', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacher] = createStaffShowMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Standalone Teacher']);
    ['membership' => $parentOnly] = createStaffShowMember($school, SchoolRole::Parent);

    actInSchoolForStaffShow($owner, $school);

    Livewire::test(StaffShow::class, ['membership' => $teacher->fresh()])
        ->assertOk()
        ->assertSee('Standalone Teacher')
        ->assertSeeHtml('data-test="staff-tab-panel-overview"');

    Livewire::test(StaffShow::class, ['membership' => $parentOnly])
        ->assertNotFound();
});

it('updates school-owned employment fields from the staff modal and validates uniqueness of staff code', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacherA] = createStaffShowMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0010']);
    ['membership' => $teacherB] = createStaffShowMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0020']);
    createStaffShowMember($otherSchool, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0055']);

    actInSchoolForStaffShow($owner, $school);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherB->id)
        ->set('form.staff_code', 'STF-0010')
        ->set('form.joined_at', '2024-06-10')
        ->call('save')
        ->assertHasErrors(['form.staff_code'])
        ->assertSee('The staff ID has already been taken.');

    expect($teacherB->fresh('staffProfile')->staffProfile?->staff_code)->toBe('STF-0020');

    // Keeping own staff_code passes uniqueness check (ignores edited profile).
    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherB->id)
        ->set('form.staff_code', 'STF-0020')
        ->set('form.joined_at', '2024-06-10')
        ->call('save')
        ->assertHasNoErrors();

    // Using a code that exists only in another school is allowed (uniqueness is scoped to school_id).
    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherB->id)
        ->set('form.role', SchoolRole::Accountant->value)
        ->set('form.staff_code', 'STF-0055')
        ->set('form.joined_at', '2024-06-10')
        ->call('save')
        ->assertHasNoErrors();

    $teacherB = $teacherB->fresh('staffProfile');

    expect($teacherB->staffProfile?->staff_code)->toBe('STF-0055')
        ->and($teacherB->staffProfile?->joined_at->toDateString())->toBe('2024-06-10')
        ->and($teacherB->staffRole())->toBe(SchoolRole::Accountant)
        ->and($teacherA->fresh('staffProfile')->staffProfile?->staff_code)->toBe('STF-0010');

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherB->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($teacherB->fresh('staffProfile')->staffProfile?->isDisabled())->toBeTrue()
        ->and($teacherB->fresh()->isDisabled())->toBeTrue();

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherB->id)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($teacherB->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue()
        ->and($teacherB->fresh()->isActive())->toBeTrue();
});

it('allows searching staff directory by staff code and renders profile avatar urls', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner, staffProfileAttributes: ['staff_code' => 'STF-0001']);
    ['membership' => $teacher] = createStaffShowMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Karan Joshi'], staffProfileAttributes: ['staff_code' => 'STF-0777']);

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

it('displays calm dual-role Parent disable copy and fails closed on disable and re-enable on Staff show', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffShowMember($school, SchoolRole::Admin);
    ['user' => $dualTeacher, 'membership' => $dualTeacherMembership] = createStaffShowMember(
        $school,
        SchoolRole::Teacher,
        userAttributes: ['name' => 'Ananya Dual'],
        staffProfileAttributes: ['staff_code' => 'STF-0044'],
    );
    ['user' => $dualAdmin, 'membership' => $dualAdminMembership] = createStaffShowMember(
        $school,
        SchoolRole::Admin,
        userAttributes: ['name' => 'Suresh Dual Admin'],
    );
    ['membership' => $singleTeacherMembership] = createStaffShowMember(
        $school,
        SchoolRole::Teacher,
        userAttributes: ['name' => 'Deepak Single'],
    );

    setPermissionsTeamId($school->id);
    foreach ([$dualTeacher, $dualAdmin] as $user) {
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $user->assignRole(SchoolRole::Parent->value);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    // Admin cannot manage another Admin, so the Edit button and the modal are left out.
    actInSchoolForStaffShow($admin, $school);
    Livewire::test(StaffShow::class, ['membership' => $dualAdminMembership])
        ->assertSeeHtml('data-test="staff-dual-role-badge"')
        ->assertDontSeeHtml('data-test="edit-staff-button"')
        ->assertDontSeeHtml('data-test="staff-form-modal"');

    // Single-role staff member does not show the dual-role badge; choosing Disabled shows the in-app warning.
    actInSchoolForStaffShow($owner, $school);
    Livewire::test(StaffShow::class, ['membership' => $singleTeacherMembership])
        ->assertDontSeeHtml('data-test="staff-dual-role-badge"');

    $modal = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $singleTeacherMembership->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee('Disable staff member');

    // Dual-role staff member shows the badge and the in-app warning, and fails closed on save.
    $showComponent = Livewire::test(StaffShow::class, ['membership' => $dualTeacherMembership])
        ->assertSeeHtml('data-test="staff-dual-role-badge"');

    $modal
        ->call('openEditModal', $dualTeacherMembership->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee('Disable staff member')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

    $showComponent
        ->dispatch(StaffFormModal::STAFF_CHANGED_EVENT)
        ->assertSeeHtml('data-test="staff-dual-role-badge"')
        ->assertSee('Disabled')
        ->assertSee('Teacher')
        ->assertSee('STF-0044');

    $dualTeacherMembership = $dualTeacherMembership->fresh('staffProfile');

    expect($dualTeacherMembership->isActive())->toBeTrue()
        ->and($dualTeacherMembership->staffProfile?->isDisabled())->toBeTrue()
        ->and($dualTeacherMembership->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($dualTeacherMembership->staffProfile?->staff_code)->toBe('STF-0044')
        ->and($dualTeacher->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and($dualTeacher->fresh()?->staffRoleForSchool($school->id))->toBeNull()
        ->and(Activity::where('event', 'membership_disabled')->where('subject_id', $dualTeacherMembership->id)->exists())->toBeTrue();

    // Re-enable in one click from Staff show restores Teacher alongside Parent.
    $modal
        ->call('openEditModal', $dualTeacherMembership->id)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors();

    $showComponent
        ->dispatch(StaffFormModal::STAFF_CHANGED_EVENT)
        ->assertSee('Active');

    $dualTeacherMembership = $dualTeacherMembership->fresh('staffProfile');

    expect($dualTeacherMembership->isActive())->toBeTrue()
        ->and($dualTeacherMembership->staffProfile?->isActive())->toBeTrue()
        ->and($dualTeacherMembership->staffProfile?->disabled_roles)->toBeNull()
        ->and($dualTeacherMembership->staffProfile?->disabled_at)->toBeNull()
        ->and($dualTeacher->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Teacher, SchoolRole::Parent]);
});

it('refreshes the Overview tab after a role change, blocks stale saves after concurrent role edits, and renders calendar joined_at', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacher] = createStaffShowMember(
        $school,
        SchoolRole::Teacher,
        staffProfileAttributes: [
            'staff_code' => 'STF-0030',
            'joined_at' => '2024-06-10',
        ],
    );

    actInSchoolForStaffShow($owner, $school);

    $staleVersion = $teacher->staffProfile->versionToken($teacher->user, $teacher);

    // Renders calendar date (10/06/2024), NOT off-by-one (09/06/2024), and uses an <h1> heading.
    $showComponent = Livewire::test(StaffShow::class, ['membership' => $teacher->id])
        ->assertSee('10/06/2024')
        ->assertDontSee('09/06/2024')
        ->assertSeeHtml('<h1')
        ->assertDontSee('Accountant');

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacher->id)
        ->set('form.role', SchoolRole::Accountant->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

    // Both parent header and Overview section reflect Accountant once the modal reports the change.
    $showComponent
        ->dispatch(StaffFormModal::STAFF_CHANGED_EVENT)
        ->assertSee('Accountant');
    $updatedTeacher = $teacher->fresh(['staffProfile', 'user']);
    expect($updatedTeacher->staffRole())->toBe(SchoolRole::Accountant)
        ->and($updatedTeacher->staffProfile?->versionToken($updatedTeacher->user, $updatedTeacher))->not->toBe($staleVersion);

    // A concurrent save holding the pre-role-change version token is rejected.
    expect(fn () => app(UpdateStaff::class)->handle($owner, $updatedTeacher, [
        'role' => SchoolRole::Teacher->value,
        'staff_code' => 'STF-0030',
        'joined_at' => '2024-06-10',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $staleVersion,
    ]))->toThrow(ValidationException::class);
});

it('returns 404 for Parent-only or Student-only memberships on staff.show and clarifies dual-role disabled access', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $parentOnly] = createStaffShowMember($school, SchoolRole::Parent);
    ['membership' => $studentOnly] = createStaffShowMember($school, SchoolRole::Student);
    ['user' => $dualUser, 'membership' => $dualMembership] = createStaffShowMember(
        $school,
        SchoolRole::Teacher,
        userAttributes: ['date_of_birth' => now()->addYear()->toDateString()],
    );

    setPermissionsTeamId($school->id);
    $dualUser->unsetRelation('roles');
    $dualUser->assignRole(SchoolRole::Parent->value);
    $dualUser->unsetRelation('roles');

    actInSchoolForStaffShow($owner, $school);

    $this->get(route('staff.show', ['school' => $school->id, 'membership' => $parentOnly->id]))
        ->assertNotFound();
    $this->get(route('staff.show', ['school' => $school->id, 'membership' => $studentOnly->id]))
        ->assertNotFound();

    actInSchoolForStaffShow($owner, $school);

    expect($owner->can('view', $parentOnly))->toBeFalse()
        ->and($owner->can('view', $studentOnly))->toBeFalse();

    // Dual-role disabled staff clarifies Parent portal access remains active and hides negative future age.
    app(UpdateStaff::class)->handle($owner, $dualMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $dualMembership->staffProfile->versionToken($dualUser, $dualMembership),
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(StaffShow::class, ['membership' => $dualMembership->id])
        ->assertSee('Staff Access')
        ->assertSee('Parent portal access remains active in this school.')
        ->assertDontSee('years)');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThanOrEqual(20);
});

it('authorizes staff.show at the route level and avoids duplicate membership queries when switching back to Overview', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacher] = createStaffShowMember($school, SchoolRole::Teacher);

    // S-4: route-level viewAny middleware blocks teachers before Livewire mount or implicit binding.
    actInSchoolForStaffShow($teacher->user, $school);
    $this->get(route('staff.show', ['school' => $school->id, 'membership' => $teacher->id]))
        ->assertForbidden();

    // P-1: a tab-switch re-render loads the staff membership once (no double query).
    actInSchoolForStaffShow($owner, $school);
    $component = Livewire::test(StaffShow::class, ['membership' => $teacher->id])
        ->call('setTab', 'documents');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $component->call('setTab', 'overview')->assertOk();
    $switchQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $membershipLookups = array_filter(
        $switchQueries,
        static fn (array $entry): bool => str_contains($entry['query'], 'from `memberships`')
            && str_contains($entry['query'], 'inner join `staff_profiles`'),
    );

    expect(count($membershipLookups))->toBe(1);

    // Re-selecting the open tab skips re-rendering the shell and Overview panel, so no HTML comes back.
    $component->call('setTab', 'overview')->assertOk()->assertSet('activeTab', 'overview');

    expect($component->effects)->not->toHaveKey('html');
});

it('re-checks view access for the staff member on every follow-up request, not only on first load', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffShowMember($school, SchoolRole::Owner);
    ['membership' => $teacher] = createStaffShowMember($school, SchoolRole::Teacher);

    actInSchoolForStaffShow($owner, $school);

    $component = Livewire::test(StaffShow::class, ['membership' => $teacher->id])->assertOk();
    $refreshComponent = Livewire::test(StaffShow::class, ['membership' => $teacher->id])->assertOk();

    // Keep viewAny allowed so a 403 can only come from the per-member view check in boot().
    $policyWithViewRevoked = new class extends MembershipPolicy
    {
        public function view(User $user, Membership $membership): bool
        {
            return false;
        }
    };

    Gate::policy(Membership::class, $policyWithViewRevoked::class);

    try {
        $component->call('setTab', 'documents')->assertForbidden();
        $refreshComponent->dispatch(StaffFormModal::STAFF_CHANGED_EVENT)->assertForbidden();
    } finally {
        Gate::policy(Membership::class, MembershipPolicy::class);
    }
});
