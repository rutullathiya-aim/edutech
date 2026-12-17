<?php

use App\Actions\Staff\ChangeStaffRole;
use App\Actions\Staff\DisableMembership;
use App\Actions\Staff\UpdateStaff;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Staff\Index as StaffIndex;
use App\Models\Activity;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Support\IndianDate;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * Extract the decoded Livewire snapshot for the StaffIndex component from HTML response.
 *
 * @return array<string, mixed>
 */
function staffIndexSnapshotFromHtml(string $html): array
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5), true);

        if (($decoded['memo']['name'] ?? null) === 'staff') {
            return $decoded;
        }
    }

    test()->fail('StaffIndex Livewire snapshot not found in response.');
}

/**
 * Create a user with a membership and optional role in a school without leaking tenant state.
 *
 * @return array{user: User, membership: Membership}
 */
function createStaffMember(
    School $school,
    ?SchoolRole $role = SchoolRole::Teacher,
    MembershipStatus $status = MembershipStatus::Active,
    ?User $existingUser = null,
    array $userAttributes = [],
): array {
    test()->seed(PermissionSeeder::class);

    $user = $existingUser ?? User::factory()->create($userAttributes);

    $membership = Membership::factory()->create([
        'school_id' => $school->id,
        'user_id' => $user->id,
        'status' => $status,
        'disabled_at' => $status === MembershipStatus::Disabled ? now() : null,
    ]);

    if ($role !== null) {
        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($school->id);
        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');
        $user->assignRole($role->value);
        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');
        setPermissionsTeamId($previousTeamId);
    }

    return [
        'user' => $user,
        'membership' => $membership,
    ];
}

/**
 * Enter a school authorization context for Livewire component tests.
 */
function actInSchoolForStaff(User $user, School $school): void
{
    test()->actingAs($user);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles');
    $user->unsetRelation('permissions');
}

it('enforces access control on the staff directory route across roles, non-members, and guests', function () {
    $this->seed(PermissionSeeder::class);
    $school = School::factory()->active()->create();

    $this->get(route('staff.index', ['school' => $school->id]))
        ->assertRedirect(route('login'));

    $outsider = User::factory()->create();
    $this->actingAs($outsider)
        ->get(route('staff.index', ['school' => $school->id]))
        ->assertNotFound();

    foreach ([SchoolRole::Teacher, SchoolRole::Accountant, SchoolRole::Parent, SchoolRole::Student] as $forbiddenRole) {
        ['user' => $member] = createStaffMember($school, $forbiddenRole);

        $this->actingAs($member)
            ->get(route('staff.index', ['school' => $school->id]))
            ->assertForbidden();
    }

    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin);

    $this->actingAs($owner)
        ->get(route('staff.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Staff');

    $this->actingAs($admin)
        ->get(route('staff.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Staff');
});

it('allows inviting, resending, and revoking via the staff screen while enforcing role hierarchy and wildcard-safe search', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();

    // Create Owner first, then Admin (matching access control test), then other staff
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin, userAttributes: ['name' => 'School Admin']);
    ['user' => $teacher] = createStaffMember($school, SchoolRole::Teacher, userAttributes: [
        'name' => 'Rohan_Teacher',
        'mobile' => '+919876543210',
    ]);
    createStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'RohanXTeacher']);
    createStaffMember($school, SchoolRole::Parent, userAttributes: ['name' => 'Parent ShouldNotAppear']);

    // Ensure permissions team ID is reset after staff creation
    setPermissionsTeamId(null);

    // Test Admin access FIRST (like access control test) before any Livewire component tests
    // This verifies the middleware and policy work correctly for Admin
    $adminResponse = $this->actingAs($admin)
        ->get(route('staff.index', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Staff');

    // Initial HTTP request to get the Livewire snapshot with proper tenant context.
    $ownerResponse = $this->actingAs($owner)
        ->get(route('staff.index', ['school' => $school->id]))
        ->assertOk();
    $ownerSnapshot = staffIndexSnapshotFromHtml($ownerResponse->getContent());

    // Set up tenant context for Livewire component test (like actInSchoolForAcademicYears does)
    actInSchoolForStaff($owner, $school);

    // Parents do not appear in the staff directory, and wildcard '_' / '%' searches are safely escaped.
    $component = Livewire::test(StaffIndex::class, $ownerSnapshot);
    $component->assertSee('Mobile');
    $component->assertSee('Rohan_Teacher');
    $component->assertSeeHtml('href="mailto:'.$teacher->email.'"');
    $component->assertSeeHtml('href="tel:+919876543210"');
    // New pattern: Edit button for each staff member (Academic Year consistency)
    $component->assertSee('data-test="edit-staff-', false);
    $component->assertSee('RohanXTeacher');

    $membershipNames = collect($component->get('staffs')->items())
        ->filter(static fn (array $row): bool => $row['membership'] !== null)
        ->pluck('name')
        ->values()
        ->toArray();
    test()->assertEquals([
        $owner->name,
        'School Admin',
        'Rohan_Teacher',
        'RohanXTeacher',
    ], $membershipNames, 'Memberships should only contain staff roles. Got: '.json_encode($membershipNames));

    $component->assertDontSee('Parent ShouldNotAppear');
    $component->set('search', '%');
    $component->assertDontSee('Rohan_Teacher');
    $component->assertSeeHtml('data-test="empty-staff-row"');
    $component->set('search', 'Rohan_');
    $component->assertSee('Rohan_Teacher');
    $component->assertDontSee('RohanXTeacher');
    $component->set('search', '9876543210');
    $component->assertSee('Rohan_Teacher');
    $component->assertDontSee('RohanXTeacher');
    $component->set('search', '');

    // Owner can invite an Admin from the UI modal.
    $component
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->assertSet('form.status', MembershipStatus::Active->value)
        ->set('form.name', 'Neha Admin')
        ->set('form.email', 'neha.admin@school.in')
        ->set('form.role', SchoolRole::Admin->value)
        ->call('save')
        ->assertHasNoErrors();

    $adminInvitation = Invitation::where('email', 'neha.admin@school.in')->firstOrFail();

    // Admin sees only Accountant & Teacher assignable options, and forging Admin role fails validation.
    // Use actInSchoolForStaff pattern like other tests (no snapshot - fresh component with proper context)
    actInSchoolForStaff($admin, $school);

    $adminComponent = Livewire::test(StaffIndex::class)
        ->assertSee('Total staff');

    expect($adminComponent->instance()->assignableRoles)->toBe([
        SchoolRole::Accountant,
        SchoolRole::Teacher,
    ]);

    $adminComponent
        ->call('openCreateModal')
        ->set('form.name', 'Escalated Admin')
        ->set('form.email', 'escalate@school.in')
        ->set('form.role', SchoolRole::Admin->value)
        ->call('save')
        ->assertHasErrors(['form.role']);

    expect(Invitation::where('email', 'escalate@school.in')->exists())->toBeFalse();

    // Unified table shows staff alongside Pending/Expired invitations, hides copy link, renders dropdown options, and hides Admin-invite resend/revoke from Admin.
    $expiredTeacherInvite = Invitation::factory()->for($school)->expired()->create([
        'name' => 'Expired Teacher',
        'email' => 'expired.t@school.in',
        'mobile' => '+919811122233',
        'role' => SchoolRole::Teacher,
        'invited_by' => $owner->id,
    ]);

    $expectedSentOn = ($expiredTeacherInvite->last_sent_at ?? $expiredTeacherInvite->created_at)
        ?->timezone(IndianDate::TIMEZONE)
        ->format('d M Y, g:i A');
    $expectedExpiresOn = $expiredTeacherInvite->expires_at
        ?->timezone(IndianDate::TIMEZONE)
        ->format('d M Y, g:i A');

    $adminComponent
        ->call('$refresh')
        ->assertSee('Rohan_Teacher')
        ->assertSee('Neha Admin')
        ->assertSee('Pending')
        ->assertSee('Expired Teacher')
        ->assertSee('Expired')
        ->assertSeeHtml('href="mailto:expired.t@school.in"')
        ->assertSeeHtml('href="tel:+919811122233"')
        ->assertDontSee('Copy link')
        ->assertDontSee('data-test="view-invitation-', false)
        ->assertDontSeeHtml('data-test="invitation-detail-modal"')
        ->assertDontSee('data-test="invitation-actions-'.$adminInvitation->id.'"', false)
        ->assertDontSee('data-test="resend-invitation-'.$adminInvitation->id.'"', false)
        ->assertDontSee('data-test="revoke-invitation-'.$adminInvitation->id.'"', false)
        ->assertSee('data-test="invitation-actions-'.$expiredTeacherInvite->id.'"', false)
        ->assertSee('data-test="resend-invitation-'.$expiredTeacherInvite->id.'"', false)
        ->assertSee('data-test="revoke-invitation-'.$expiredTeacherInvite->id.'"', false)
        ->assertSee('wire:confirm="Revoke the invitation for Expired Teacher? They will no longer be able to accept it."', false)
        ->set('statusFilter', 'pending')
        ->assertSee('Neha Admin')
        ->assertSee('Expired Teacher')
        ->assertDontSee('Rohan_Teacher')
        ->call('revokeInvitation', $expiredTeacherInvite->id);

    expect($adminComponent->get('canActOnRows'))->toBeFalse();
    expect($expiredTeacherInvite->fresh()->isRevoked())->toBeTrue();
    expect($teacher->email)->not->toBeNull();
});

it('prevents Admins from managing Owners or Admins and blocks anyone from acting on themselves', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner, 'membership' => $ownerMembership] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin, 'membership' => $adminMembership] = createStaffMember($school, SchoolRole::Admin);
    ['user' => $otherAdmin, 'membership' => $otherAdminMembership] = createStaffMember($school, SchoolRole::Admin);
    ['user' => $teacher, 'membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);

    // Admin sees Edit button for Teacher only (not Owner, self Admin, or other Admin).
    actInSchoolForStaff($admin, $school);

    Livewire::test(StaffIndex::class)
        ->assertDontSee('data-test="edit-staff-'.$ownerMembership->id.'"', false)
        ->assertDontSee('data-test="edit-staff-'.$adminMembership->id.'"', false)
        ->assertDontSee('data-test="edit-staff-'.$otherAdminMembership->id.'"', false)
        ->assertSee('data-test="edit-staff-'.$teacherMembership->id.'"', false);

    foreach ([$ownerMembership, $adminMembership, $otherAdminMembership] as $protectedTarget) {
        // Attempting to open edit modal for protected targets is forbidden
        Livewire::test(StaffIndex::class)
            ->call('openEditModal', $protectedTarget->id)
            ->assertForbidden();

        // Direct action calls are also forbidden
        expect(fn () => app(UpdateStaff::class)->handle($admin, $protectedTarget, [
            'name' => $protectedTarget->user->name,
            'email' => $protectedTarget->user->email,
            'role' => SchoolRole::Teacher->value,
            'status' => MembershipStatus::Active->value,
            'expected_version' => $protectedTarget->versionToken(),
        ]))->toThrow(AuthorizationException::class);
    }

    // Owner cannot act on themselves either.
    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffIndex::class)
        ->assertDontSee('data-test="edit-staff-'.$ownerMembership->id.'"', false)
        ->call('openEditModal', $ownerMembership->id)
        ->assertForbidden();
});

it('prevents the sole active Owner from being demoted or disabled', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner, 'membership' => $ownerMembership] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin);

    actInSchoolForStaff($owner, $school);

    expect(fn () => app(ChangeStaffRole::class)->handle($owner, $ownerMembership, SchoolRole::Admin))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(DisableMembership::class)->handle($owner, $ownerMembership))
        ->toThrow(AuthorizationException::class);

    actInSchoolForStaff($admin, $school);

    expect(fn () => app(ChangeStaffRole::class)->handle($admin, $ownerMembership, SchoolRole::Teacher))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(DisableMembership::class)->handle($admin, $ownerMembership))
        ->toThrow(AuthorizationException::class);

    expect($ownerMembership->fresh()->isActive())->toBeTrue()
        ->and($owner->staffRoleForSchool($school->id))->toBe(SchoolRole::Owner);
});

it('changes only staff roles inside the current school and records old and new roles in audit log', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $owner] = createStaffMember($schoolA, SchoolRole::Owner);
    ['user' => $targetUser, 'membership' => $targetMembership] = createStaffMember($schoolA, SchoolRole::Teacher);

    // Give the user a Parent role in School A AND an Owner role in School B.
    setPermissionsTeamId($schoolA->id);
    $targetUser->unsetRelation('roles');
    $targetUser->assignRole(SchoolRole::Parent->value);

    createStaffMember($schoolB, SchoolRole::Owner, existingUser: $targetUser);

    actInSchoolForStaff($owner, $schoolA);

    Livewire::test(StaffIndex::class)
        ->call('openEditModal', $targetMembership->id)
        ->assertSet('showFormModal', true)
        ->set('form.role', SchoolRole::Accountant->value)
        ->call('save')
        ->assertHasNoErrors();

    // Exactly one staff role (Accountant) remains in School A, while Parent in School A and Owner in School B stay intact.
    setPermissionsTeamId($schoolA->id);
    $targetUser->unsetRelation('roles');
    expect($targetUser->hasRole(SchoolRole::Accountant->value))->toBeTrue()
        ->and($targetUser->hasRole(SchoolRole::Teacher->value))->toBeFalse()
        ->and($targetUser->hasRole(SchoolRole::Parent->value))->toBeTrue()
        ->and($targetUser->staffRoleForSchool($schoolB->id))->toBe(SchoolRole::Owner);

    // Forged Owner role assignment by Owner is refused cleanly.
    Livewire::test(StaffIndex::class)
        ->call('openEditModal', $targetMembership->id)
        ->set('form.role', SchoolRole::Owner->value)
        ->call('save')
        ->assertHasErrors(['form.role']);

    $audit = Activity::where('event', 'role_changed')
        ->where('subject_id', $targetMembership->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->school_id)->toBe($schoolA->id)
        ->and($audit->causer_id)->toBe($owner->id)
        ->and($audit->properties->get('old_role'))->toBe('Teacher')
        ->and($audit->properties->get('new_role'))->toBe('Accountant');
});

it('disables a staff member with immediate 404 access revocation and restores the same role on re-enable', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $owner] = createStaffMember($schoolA, SchoolRole::Owner);
    ['user' => $staffUser, 'membership' => $membershipA] = createStaffMember($schoolA, SchoolRole::Teacher);
    createStaffMember($schoolB, SchoolRole::Admin, existingUser: $staffUser);

    $this->actingAs($staffUser)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk();

    // Disable in School A via Livewire screen (new pattern: edit modal with status dropdown).
    actInSchoolForStaff($owner, $schoolA);

    Livewire::test(StaffIndex::class)
        ->call('openEditModal', $membershipA->id)
        ->assertSet('showFormModal', true)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->call('save');

    expect($membershipA->fresh()->isActive())->toBeFalse()
        ->and($membershipA->fresh()->disabled_at)->not->toBeNull()
        ->and($staffUser->staffRoleForSchool($schoolA->id))->toBe(SchoolRole::Teacher);

    $disableAudit = Activity::where('event', 'membership_disabled')
        ->where('subject_id', $membershipA->id)
        ->first();
    expect($disableAudit)->not->toBeNull()
        ->and($disableAudit->school_id)->toBe($schoolA->id)
        ->and($disableAudit->causer_id)->toBe($owner->id);

    // Next request to School A immediately fails with 404, while School B remains accessible.
    CurrentSchool::forget();
    setPermissionsTeamId(null);

    $this->actingAs($staffUser)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertNotFound();

    $this->actingAs($staffUser)
        ->get(route('dashboard', ['school' => $schoolB->id]))
        ->assertOk();

    // Owner filters to Disabled status and re-enables the member via edit modal, restoring access with the exact same role.
    actInSchoolForStaff($owner, $schoolA);

    Livewire::test(StaffIndex::class)
        ->set('statusFilter', MembershipStatus::Disabled->value)
        ->assertSee($staffUser->name)
        ->call('openEditModal', $membershipA->id)
        ->assertSet('showFormModal', true)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save');

    expect($membershipA->fresh()->isActive())->toBeTrue()
        ->and($membershipA->fresh()->disabled_at)->toBeNull()
        ->and($staffUser->staffRoleForSchool($schoolA->id))->toBe(SchoolRole::Teacher);

    $enableAudit = Activity::where('event', 'membership_enabled')
        ->where('subject_id', $membershipA->id)
        ->first();
    expect($enableAudit)->not->toBeNull()
        ->and($enableAudit->school_id)->toBe($schoolA->id)
        ->and($enableAudit->causer_id)->toBe($owner->id);

    CurrentSchool::forget();
    setPermissionsTeamId(null);

    $this->actingAs($staffUser)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk();
});

it('blocks cross-school membership and invitation forging over Livewire and actions and locks editingMembershipId', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $adminA] = createStaffMember($schoolA, SchoolRole::Admin);
    ['membership' => $teacherMembershipB] = createStaffMember($schoolB, SchoolRole::Teacher);
    ['membership' => $disabledMembershipB] = createStaffMember($schoolB, SchoolRole::Teacher, MembershipStatus::Disabled);

    CurrentSchool::set($schoolB);
    $invitationB = Invitation::factory()->for($schoolB)->pending()->create(['role' => SchoolRole::Teacher]);
    CurrentSchool::forget();

    actInSchoolForStaff($adminA, $schoolA);

    // Attempting to tamper locked editingId is rejected.
    expect(fn () => Livewire::test(StaffIndex::class)
        ->set('editingId', $teacherMembershipB->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Old methods no longer exist; new pattern uses openEditModal with status dropdown.
    foreach (['openEditModal'] as $method) {
        $target = $teacherMembershipB->id;

        Livewire::test(StaffIndex::class)
            ->call($method, $target)
            ->assertNotFound();
    }

    foreach (['resendInvitation', 'revokeInvitation'] as $inviteMethod) {
        Livewire::test(StaffIndex::class)
            ->call($inviteMethod, $invitationB->id)
            ->assertNotFound();
    }

    // Direct action calls with cross-school membership are rejected
    expect(fn () => app(UpdateStaff::class)->handle($adminA, $teacherMembershipB, [
        'name' => $teacherMembershipB->user->name,
        'email' => $teacherMembershipB->user->email,
        'role' => SchoolRole::Accountant->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $teacherMembershipB->versionToken(),
    ]))->toThrow(ModelNotFoundException::class);

    expect($teacherMembershipB->fresh()->isActive())->toBeTrue()
        ->and($disabledMembershipB->fresh()->isActive())->toBeFalse()
        ->and($invitationB->fresh()->isRevoked())->toBeFalse();
});

it('executes a fixed number of database queries for the staff list whether a school has 5 or 50 staff', function () {
    $smallSchool = School::factory()->active()->create();
    $largeSchool = School::factory()->active()->create();

    ['user' => $smallOwner] = createStaffMember($smallSchool, SchoolRole::Owner);
    ['user' => $largeOwner] = createStaffMember($largeSchool, SchoolRole::Owner);

    for ($index = 1; $index <= 4; $index++) {
        createStaffMember($smallSchool, SchoolRole::Teacher, userAttributes: ['name' => "Small Teacher {$index}"]);
    }

    for ($index = 1; $index <= 49; $index++) {
        createStaffMember($largeSchool, SchoolRole::Teacher, userAttributes: ['name' => "Large Teacher {$index}"]);
    }

    // Warm caches with an initial render so both measurements reflect steady-state runtime queries.
    $this->actingAs($smallOwner)->get(route('staff.index', ['school' => $smallSchool->id]))->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($smallOwner)->get(route('staff.index', ['school' => $smallSchool->id]))->assertOk();
    $smallQueryCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->actingAs($largeOwner)->get(route('staff.index', ['school' => $largeSchool->id]))->assertOk();
    $largeQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueryCount)
        ->toBe($smallQueryCount)
        ->toBeLessThanOrEqual(15);
});

it('filters memberships accurately by school role using withSchoolRole scope', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['membership' => $ownerA] = createStaffMember($schoolA, SchoolRole::Owner);
    ['membership' => $teacherA] = createStaffMember($schoolA, SchoolRole::Teacher);
    ['membership' => $parentA] = createStaffMember($schoolA, SchoolRole::Parent);
    ['membership' => $teacherB] = createStaffMember($schoolB, SchoolRole::Teacher);

    expect(Membership::query()->where('school_id', $schoolA->id)->withSchoolRole(SchoolRole::Owner)->pluck('id')->all())
        ->toBe([$ownerA->id]);

    expect(Membership::query()->withSchoolRole([SchoolRole::Teacher], $schoolA->id)->pluck('id')->all())
        ->toBe([$teacherA->id]);

    expect(Membership::query()->withSchoolRole(SchoolRole::staffCases(), $schoolA->id)->pluck('id')->all())
        ->toEqualCanonicalizing([$ownerA->id, $teacherA->id])
        ->not->toContain($parentA->id, $teacherB->id);

    expect(Membership::query()->withSchoolRole([], $schoolA->id)->count())->toBe(0);
});

it('handles disabled-edit validation errors cleanly, avoids duplicate status audit rows, shows live disable warning, and unifies pending invitations in one table', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Aarti Patel']);

    CurrentSchool::set($school);
    Invitation::factory()->for($school)->pending()->create([
        'name' => 'Pending Member',
        'email' => 'pending.member@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    Invitation::factory()->for($school)->expired()->create([
        'name' => 'Expired Member',
        'email' => 'expired.member@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    actInSchoolForStaff($owner, $school);

    // Pending invitations stat reflects pending (non-expired) invitations while unified All statuses displays staff and invitations.
    $component = Livewire::test(StaffIndex::class)
        ->assertSeeHtml('data-test="school-header"')
        ->assertSee('Manage staff members, roles, access status, and invitations.')
        ->assertSeeHtml('data-test="no-current-year-warning"')
        ->assertSee('Aarti Patel')
        ->assertSee('Pending Member')
        ->assertSee('Expired Member');
    expect($component->get('stats')['pending_invitations'])->toBe(1);

    // Selecting Disabled status in modal renders the live warning banner with the member name.
    $component
        ->call('openEditModal', $teacherMembership->id)
        ->assertSeeHtml('disabled');

    expect($component->html())
        ->not->toMatch('/data-test="staff-(?:name|email)-input"[^>]*\breadonly\b/');

    $component
        ->set('form.status', MembershipStatus::Disabled->value)
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee('Disabling Aarti Patel will immediately revoke their access to this school.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    // Status change uses withoutModelLogging so only domain event is recorded (no duplicate 'updated' membership log).
    $auditEvents = Activity::where('subject_id', $teacherMembership->id)
        ->orderBy('id')
        ->pluck('event')
        ->all();
    expect($auditEvents)->toBe(['created', 'membership_disabled']);

    // Status dropdown filters cleanly between All statuses (includes Pending), Pending, Disabled, and Active without tab buttons.
    $component
        ->assertDontSeeHtml('data-test="staff-tabs"')
        ->assertSeeHtml('staff-filter-status-pending')
        ->assertSee('Aarti Patel')
        ->assertSee('Pending Member')
        ->set('statusFilter', 'pending')
        ->assertSee('Pending Member')
        ->assertSee('Expired Member')
        ->assertDontSee('Aarti Patel')
        ->assertDontSee($owner->name)
        ->set('statusFilter', MembershipStatus::Disabled->value)
        ->assertSee('Aarti Patel')
        ->assertDontSee('Pending Member')
        ->assertDontSee($owner->name)
        ->set('statusFilter', MembershipStatus::Active->value)
        ->assertSee($owner->name)
        ->assertDontSee('Aarti Patel')
        ->assertDontSee('Pending Member')
        ->call('resetFilters')
        ->assertSet('statusFilter', '')
        ->assertSee('Aarti Patel')
        ->assertSee($owner->name)
        ->assertSee('Pending Member')
        ->assertSee('Expired Member');

    // Editing a disabled member keeps modal open on validation errors (e.g., stale expected_version or disallowed role edit).
    $disabledModal = Livewire::test(StaffIndex::class)
        ->set('statusFilter', MembershipStatus::Disabled->value)
        ->call('openEditModal', $teacherMembership->id);

    DB::table('memberships')
        ->where('id', $teacherMembership->id)
        ->update(['updated_at' => now()->addSeconds(5)]);

    $disabledModal
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasErrors(['form.membership'])
        ->assertSet('showFormModal', true);

    $disabledModal
        ->call('openEditModal', $teacherMembership->id)
        ->set('form.role', SchoolRole::Accountant->value)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasErrors(['form.membership'])
        ->assertSet('showFormModal', true);

    expect($teacherMembership->fresh()->isDisabled())->toBeTrue();

    // Valid re-enable succeeds and writes only membership_enabled without duplicate generic 'updated' row.
    $disabledModal
        ->call('openEditModal', $teacherMembership->id)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    expect($teacherMembership->fresh()->isActive())->toBeTrue();
    expect(Activity::where('subject_id', $teacherMembership->id)->orderBy('id')->pluck('event')->all())
        ->toBe(['created', 'membership_disabled', 'membership_enabled']);
});

it('filters staff memberships and invitations by role, combines with status and search, and rejects non-staff roles', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner, userAttributes: ['name' => 'Rajesh Owner']);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin, userAttributes: ['name' => 'Kavita Admin']);
    ['user' => $accountant] = createStaffMember($school, SchoolRole::Accountant, userAttributes: ['name' => 'Ramesh Accountant']);
    ['user' => $activeTeacher] = createStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Sneha Teacher']);
    createStaffMember($school, SchoolRole::Teacher, MembershipStatus::Disabled, userAttributes: ['name' => 'Suresh Former Teacher']);

    Invitation::factory()->for($school)->create([
        'name' => 'Priya Invited Teacher',
        'email' => 'priya.invite@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    Invitation::factory()->for($school)->create([
        'name' => 'Deepak Invited Accountant',
        'email' => 'deepak.invite@school.in',
        'role' => SchoolRole::Accountant,
    ]);

    actInSchoolForStaff($owner, $school);

    $component = Livewire::test(StaffIndex::class)
        ->assertSeeHtml('data-test="staff-role-filter"')
        ->assertSeeHtml('staff-filter-role-Owner')
        ->assertSeeHtml('staff-filter-role-Admin')
        ->assertSeeHtml('staff-filter-role-Accountant')
        ->assertSeeHtml('staff-filter-role-Teacher')
        ->assertDontSeeHtml('staff-filter-role-Parent')
        ->assertDontSeeHtml('staff-filter-role-Student')
        ->set('roleFilter', SchoolRole::Teacher->value)
        ->assertSet('hasActiveFilters', true)
        ->assertSee('Sneha Teacher')
        ->assertSee('Suresh Former Teacher')
        ->assertSee('Priya Invited Teacher')
        ->assertDontSee('Rajesh Owner')
        ->assertDontSee('Kavita Admin')
        ->assertDontSee('Ramesh Accountant')
        ->assertDontSee('Deepak Invited Accountant')
        ->set('statusFilter', MembershipStatus::Active->value)
        ->assertSee('Sneha Teacher')
        ->assertDontSee('Suresh Former Teacher')
        ->assertDontSee('Priya Invited Teacher')
        ->set('statusFilter', 'pending')
        ->assertSee('Priya Invited Teacher')
        ->assertDontSee('Sneha Teacher')
        ->assertDontSee('Deepak Invited Accountant')
        ->set('roleFilter', SchoolRole::Accountant->value)
        ->assertSee('Deepak Invited Accountant')
        ->assertDontSee('Priya Invited Teacher')
        ->set('statusFilter', '')
        ->set('search', 'Ramesh')
        ->assertSee('Ramesh Accountant')
        ->assertDontSee('Deepak Invited Accountant')
        ->call('resetFilters')
        ->assertSet('roleFilter', '')
        ->assertSet('statusFilter', '')
        ->assertSet('search', '')
        ->assertSet('hasActiveFilters', false)
        ->assertSee('Rajesh Owner')
        ->assertSee('Priya Invited Teacher');

    foreach ([SchoolRole::Parent->value, SchoolRole::Student->value, 'bogus', null, ['nested']] as $invalidRole) {
        $component->set('roleFilter', $invalidRole)
            ->assertSet('roleFilter', '')
            ->assertSee('Rajesh Owner')
            ->assertSee('Priya Invited Teacher');
    }

    expect($activeTeacher)->not->toBeNull()
        ->and($admin)->not->toBeNull()
        ->and($accountant)->not->toBeNull();
});

it('renders valid JavaScript action expressions without raw @js directives on staff actions', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);
    $invitation = Invitation::factory()->for($school)->create([
        'role' => SchoolRole::Teacher,
    ]);

    actInSchoolForStaff($owner, $school);

    $this->get(route('staff.index', $school))
        ->assertOk()
        ->assertDontSee('@js(', false)
        ->assertSee("openEditModal('{$teacherMembership->id}')", false)
        ->assertSee("resendInvitation('{$invitation->id}')", false)
        ->assertSee("revokeInvitation('{$invitation->id}')", false);
});

it('paginates combined staff members and invitations and resets page when filtering', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner, userAttributes: ['name' => 'Aa Owner']);

    $baseJoined = now()->subDays(40);
    for ($index = 1; $index <= 26; $index++) {
        $label = str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        ['membership' => $teacherMembership] = createStaffMember(
            $school,
            SchoolRole::Teacher,
            userAttributes: ['name' => "Teacher {$label}"],
        );
        $teacherMembership->joined_at = $baseJoined->copy()->addMinutes($index);
        $teacherMembership->save();
    }

    actInSchoolForStaff($owner, $school);

    $component = Livewire::test(StaffIndex::class)
        ->assertSee('Teacher 01')
        ->assertDontSee('Teacher 26')
        ->call('gotoPage', 2)
        ->assertSee('Teacher 26')
        ->assertDontSee('Teacher 01')
        ->set('search', 'Teacher 01')
        ->assertSee('Teacher 01');

    expect($component->get('staffs')->total())->toBe(1)
        ->and($component->get('staffs')->currentPage())->toBe(1);
});
