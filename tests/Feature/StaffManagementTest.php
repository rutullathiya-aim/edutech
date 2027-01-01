<?php

use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Staff\InviteStaff;
use App\Actions\Staff\ResendInvitation;
use App\Actions\Staff\RevokeInvitation;
use App\Actions\Staff\UpdateStaff;
use App\Concerns\StaffValidationRules;
use App\Enums\MembershipStatus;
use App\Enums\SchoolPermission;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\StaffStatusFilter;
use App\Livewire\Staff\Index as StaffIndex;
use App\Livewire\Staff\InvitationActionModal;
use App\Livewire\Staff\StaffFormModal;
use App\Models\Activity;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\User;
use App\Notifications\StaffInvitationNotification;
use App\Queries\StaffDirectoryQuery;
use App\Support\TenantPermissions;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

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
 * Create a user with a membership, optional staff profile, and optional role in a school without leaking tenant state.
 *
 * @param  array<string, mixed>  $userAttributes
 * @param  array<string, mixed>  $staffProfileAttributes
 * @return array{user: User, membership: Membership}
 */
function createStaffMember(
    School $school,
    ?SchoolRole $role = SchoolRole::Teacher,
    MembershipStatus $status = MembershipStatus::Active,
    ?User $existingUser = null,
    array $userAttributes = [],
    array $staffProfileAttributes = [],
): array {
    test()->seed(PermissionSeeder::class);

    $user = $existingUser ?? User::factory()->create($userAttributes);

    $membership = Membership::factory()->create([
        'school_id' => $school->id,
        'user_id' => $user->id,
        'status' => $status,
        'disabled_at' => $status === MembershipStatus::Disabled ? now() : null,
    ]);

    if ($role !== null && $role->isStaff()) {
        $profileFactory = $status === MembershipStatus::Disabled
            ? StaffProfile::factory()->disabled([$role->value])
            : StaffProfile::factory()->active();

        $profileFactory
            ->for($school)
            ->for($membership)
            ->create($staffProfileAttributes);
    }

    if ($role !== null && ($status === MembershipStatus::Active || ! $role->isStaff())) {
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
        'membership' => $membership->fresh('staffProfile'),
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
    $this->actingAs($admin)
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
    Livewire::test(StaffFormModal::class)
        ->call('openCreateModal')
        ->assertSet('showFormModal', true)
        ->assertSet('form.status', MembershipStatus::Active->value)
        ->set('form.name', 'Neha Admin')
        ->set('form.email', 'neha.admin@school.in')
        ->set('form.role', SchoolRole::Admin->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

    $adminInvitation = Invitation::where('email', 'neha.admin@school.in')->firstOrFail();

    // Admin sees only Accountant & Teacher assignable options, and forging Admin role fails validation.
    // Use actInSchoolForStaff pattern like other tests (no snapshot - fresh component with proper context)
    actInSchoolForStaff($admin, $school);

    $adminComponent = Livewire::test(StaffIndex::class)
        ->assertSee('Total staff');

    $adminModal = Livewire::test(StaffFormModal::class);

    expect($adminModal->instance()->assignableRoles)->toBe([
        SchoolRole::Accountant,
        SchoolRole::Teacher,
    ]);

    $adminModal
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
        ->assertDontSee('wire:confirm', false)
        ->set('statusFilter', 'pending')
        ->assertSee('Neha Admin')
        ->assertDontSee('Expired Teacher')
        ->assertDontSee('Rohan_Teacher')
        ->set('statusFilter', 'expired')
        ->assertSee('Expired Teacher')
        ->assertDontSee('Neha Admin')
        ->assertDontSee('Rohan_Teacher');

    Livewire::test(InvitationActionModal::class)
        ->call('confirmResendInvitation', $expiredTeacherInvite->id)
        ->assertSet('showInvitationModal', true)
        ->assertSee('Resend the invitation to Expired Teacher?')
        ->assertSee($expiredTeacherInvite->email)
        ->assertSee('data-test="confirm-resend-invitation-button"', false)
        ->assertDontSee('data-test="confirm-revoke-invitation-button"', false)
        ->set('showInvitationModal', false)
        ->assertSet('confirmingInvitationId', null)
        ->assertSet('confirmingInvitationAction', null)
        ->assertSet('confirmingInvitationName', '')
        ->assertSet('confirmingInvitationEmail', '')
        ->set('showInvitationModal', true)
        ->assertDontSee('data-test="confirm-resend-invitation-button"', false)
        ->call('confirmRevokeInvitation', $expiredTeacherInvite->id)
        ->assertSet('showInvitationModal', true)
        ->assertSee('Revoke the invitation for Expired Teacher?')
        ->assertSee('data-test="confirm-revoke-invitation-button"', false)
        ->call('revokeInvitation', $expiredTeacherInvite->id)
        ->assertSet('showInvitationModal', false)
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

    $adminComponent
        ->dispatch(StaffFormModal::STAFF_CHANGED_EVENT)
        ->assertDontSee('Expired Teacher');

    expect($adminComponent->get('canActOnRows'))->toBeFalse();
    expect($expiredTeacherInvite->fresh()->isRevoked())->toBeTrue();
    expect($teacher->email)->not->toBeNull();
});

it('prevents Admins from managing Owners or other Admins and blocks anyone from changing their own role', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner, 'membership' => $ownerMembership] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin, 'membership' => $adminMembership] = createStaffMember($school, SchoolRole::Admin);
    ['user' => $otherAdmin, 'membership' => $otherAdminMembership] = createStaffMember($school, SchoolRole::Admin);
    ['user' => $teacher, 'membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);

    // Admin sees Edit for Teacher and for their own employment details, not for Owner or the other Admin.
    actInSchoolForStaff($admin, $school);

    Livewire::test(StaffIndex::class)
        ->assertDontSee('data-test="edit-staff-'.$ownerMembership->id.'"', false)
        ->assertSee('data-test="edit-staff-'.$adminMembership->id.'"', false)
        ->assertDontSee('data-test="edit-staff-'.$otherAdminMembership->id.'"', false)
        ->assertSee('data-test="edit-staff-'.$teacherMembership->id.'"', false);

    foreach ([$ownerMembership, $otherAdminMembership] as $protectedTarget) {
        Livewire::test(StaffFormModal::class)
            ->call('openEditModal', $protectedTarget->id)
            ->assertForbidden();
    }

    // Role changes are refused for the Owner, the other Admin, and the Admin's own record alike.
    foreach ([$ownerMembership, $adminMembership, $otherAdminMembership] as $protectedTarget) {
        expect(fn () => app(UpdateStaff::class)->handle($admin, $protectedTarget, [
            'name' => $protectedTarget->user->name,
            'email' => $protectedTarget->user->email,
            'role' => SchoolRole::Teacher->value,
            'status' => MembershipStatus::Active->value,
            'expected_version' => $protectedTarget->staffProfile->versionToken($protectedTarget->user, $protectedTarget),
        ]))->toThrow(AuthorizationException::class);
    }

    // The Owner, whom no one else may manage, gets Edit on their own row for their employment details.
    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffIndex::class)
        ->assertSee('data-test="edit-staff-'.$ownerMembership->id.'"', false);
});

it('prevents the sole active Owner from being demoted or disabled', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner, 'membership' => $ownerMembership] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin);

    actInSchoolForStaff($owner, $school);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $ownerMembership, [
        'role' => SchoolRole::Admin->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $ownerMembership->staffProfile->versionToken($ownerMembership->user, $ownerMembership),
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $ownerMembership, [
        'name' => $owner->name,
        'email' => $owner->email,
        'role' => SchoolRole::Owner->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $ownerMembership->staffProfile->versionToken($ownerMembership->user, $ownerMembership),
    ]))->toThrow(AuthorizationException::class);

    actInSchoolForStaff($admin, $school);

    expect(fn () => app(UpdateStaff::class)->handle($admin, $ownerMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $ownerMembership->staffProfile->versionToken($ownerMembership->user, $ownerMembership),
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($admin, $ownerMembership, [
        'name' => $owner->name,
        'email' => $owner->email,
        'role' => SchoolRole::Owner->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $ownerMembership->staffProfile->versionToken($ownerMembership->user, $ownerMembership),
    ]))->toThrow(AuthorizationException::class);

    expect($ownerMembership->fresh('staffProfile')->isActive())->toBeTrue()
        ->and($ownerMembership->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue()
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

    Livewire::test(StaffFormModal::class)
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
    Livewire::test(StaffFormModal::class)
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

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $membershipA->id)
        ->assertSet('showFormModal', true)
        ->assertSeeHtml('novalidate')
        ->assertDontSeeHtml('wire:confirm')
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee("Disable {$staffUser->name}?")
        ->assertDontSeeHtml('data-test="class-teacher-disable-warning"')
        ->set('form.status', MembershipStatus::Disabled->value)
        ->call('save');

    expect($membershipA->fresh('staffProfile')->isActive())->toBeFalse()
        ->and($membershipA->fresh('staffProfile')->disabled_at)->not->toBeNull()
        ->and($membershipA->fresh('staffProfile')->staffProfile?->isDisabled())->toBeTrue()
        ->and($membershipA->fresh('staffProfile')->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($staffUser->staffRoleForSchool($schoolA->id))->toBeNull()
        ->and($membershipA->fresh('staffProfile')->staffRole())->toBe(SchoolRole::Teacher);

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
        ->assertSee($staffUser->name);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $membershipA->id)
        ->assertSet('showFormModal', true)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save');

    expect($membershipA->fresh('staffProfile')->isActive())->toBeTrue()
        ->and($membershipA->fresh('staffProfile')->disabled_at)->toBeNull()
        ->and($membershipA->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue()
        ->and($membershipA->fresh('staffProfile')->staffProfile?->disabled_roles)->toBeNull()
        ->and($membershipA->fresh('staffProfile')->staffProfile?->disabled_at)->toBeNull()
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

it('revokes open staff invitations sent by a staff member who is disabled', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin, 'membership' => $adminMembership] = createStaffMember($school, SchoolRole::Admin);

    $pendingInvite = Invitation::factory()->for($school)->pending()->create([
        'role' => SchoolRole::Teacher,
        'invited_by' => $admin->id,
    ]);
    $expiredInvite = Invitation::factory()->for($school)->expired()->create([
        'role' => SchoolRole::Accountant,
        'invited_by' => $admin->id,
    ]);
    $ownerInvite = Invitation::factory()->for($school)->pending()->create([
        'role' => SchoolRole::Teacher,
        'invited_by' => $owner->id,
    ]);

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $adminMembership->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($pendingInvite->fresh()->isRevoked())->toBeTrue()
        ->and($expiredInvite->fresh()->isRevoked())->toBeTrue()
        ->and($ownerInvite->fresh()->isRevoked())->toBeFalse();

    $revocationReasons = Activity::query()
        ->where('event', 'invitation_revoked')
        ->whereIn('subject_id', [$pendingInvite->id, $expiredInvite->id])
        ->get()
        ->map(static fn (Activity $activity): mixed => $activity->properties->get('reason'))
        ->all();

    expect($revocationReasons)->toBe(['inviter_disabled', 'inviter_disabled']);
});

it('keeps sent invitations on same-role edits and revokes the ones the sender can no longer send after a demotion', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin, 'membership' => $adminMembership] = createStaffMember($school, SchoolRole::Admin);

    $sentInvite = Invitation::factory()->for($school)->pending()->create([
        'role' => SchoolRole::Accountant,
        'invited_by' => $admin->id,
    ]);

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $adminMembership->id)
        ->set('form.staff_code', 'STF-0420')
        ->call('save')
        ->assertHasNoErrors();

    expect($sentInvite->fresh()->isRevoked())->toBeFalse();

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $adminMembership->id)
        ->set('form.role', SchoolRole::Teacher->value)
        ->call('save')
        ->assertHasNoErrors();

    $revocation = Activity::query()
        ->where('event', 'invitation_revoked')
        ->where('subject_id', $sentInvite->id)
        ->sole();

    expect($sentInvite->fresh()->isRevoked())->toBeTrue()
        ->and($revocation->properties->get('reason'))->toBe('inviter_role_changed');
});

it('tells the user when saving the staff modal changed nothing', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'No changes to save.');

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->set('form.staff_code', 'STF-0421')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Staff member updated.');
});

it('treats case and spacing variants of a staff ID as the same ID', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    createStaffMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF 0700']);
    ['membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->set('form.staff_code', ' stf   0700 ')
        ->call('save')
        ->assertHasErrors(['form.staff_code'])
        ->assertSee('The staff ID has already been taken.');

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->set('form.staff_code', ' stf   0701 ')
        ->call('save')
        ->assertHasNoErrors();

    expect($teacherMembership->fresh('staffProfile')->staffProfile?->staff_code)->toBe('STF 0701');
});

it('blocks cross-school membership and invitation forging over Livewire and actions and locks editingId', function () {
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
    expect(fn () => Livewire::test(StaffFormModal::class)
        ->set('editingId', $teacherMembershipB->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembershipB->id)
        ->assertNotFound();

    foreach (['confirmResendInvitation', 'resendInvitation', 'confirmRevokeInvitation', 'revokeInvitation'] as $inviteMethod) {
        Livewire::test(InvitationActionModal::class)
            ->call($inviteMethod, $invitationB->id)
            ->assertNotFound();
    }

    // Direct action calls with cross-school membership are rejected
    expect(fn () => app(UpdateStaff::class)->handle($adminA, $teacherMembershipB, [
        'name' => $teacherMembershipB->user->name,
        'email' => $teacherMembershipB->user->email,
        'role' => SchoolRole::Accountant->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $teacherMembershipB->staffProfile->versionToken($teacherMembershipB->user, $teacherMembershipB),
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
    expect($component->get('stats')['pending_invitations'])->toBe(1)
        ->and($component->get('stats')['disabled_count'])->toBe(0);

    // Selecting Disabled status in modal switches the submit button and shows the in-app warning.
    $modal = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->assertSeeHtml('disabled');

    expect($modal->html())
        ->not->toMatch('/data-test="staff-(?:name|email)-input"[^>]*\breadonly\b/');

    $modal
        ->set('form.status', MembershipStatus::Disabled->value)
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee('Disable staff member')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false)
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

    // The directory re-reads its data when the modal reports the change.
    $component->dispatch(StaffFormModal::STAFF_CHANGED_EVENT);
    expect($component->get('stats')['disabled_count'])->toBe(1);

    // Status changes emit only unified domain events in the `staff` stream (no duplicate lifecycle model logs).
    $auditEvents = Activity::where('subject_id', $teacherMembership->id)
        ->orderBy('id')
        ->pluck('event')
        ->all();
    expect($auditEvents)->toBe(['membership_disabled']);

    // Status dropdown filters cleanly between All statuses, Pending (non-expired only), Expired, Disabled, and Active.
    $component
        ->assertDontSeeHtml('data-test="staff-tabs"')
        ->assertSeeHtml('staff-filter-status-pending')
        ->assertSeeHtml('staff-filter-status-expired')
        ->assertSee('Aarti Patel')
        ->assertSee('Pending Member')
        ->assertSee('Expired Member')
        ->set('statusFilter', 'pending')
        ->assertSee('Pending Member')
        ->assertDontSee('Expired Member')
        ->assertDontSee('Aarti Patel')
        ->assertDontSee($owner->name)
        ->set('statusFilter', 'expired')
        ->assertSee('Expired Member')
        ->assertDontSee('Pending Member')
        ->assertDontSee('Aarti Patel')
        ->assertDontSee($owner->name)
        ->set('statusFilter', MembershipStatus::Disabled->value)
        ->assertSee('Aarti Patel')
        ->assertDontSee('Pending Member')
        ->assertDontSee('Expired Member')
        ->assertDontSee($owner->name)
        ->set('statusFilter', MembershipStatus::Active->value)
        ->assertSee($owner->name)
        ->assertDontSee('Aarti Patel')
        ->assertDontSee('Pending Member')
        ->assertDontSee('Expired Member')
        ->call('resetFilters')
        ->assertSet('statusFilter', '')
        ->assertSee('Aarti Patel')
        ->assertSee($owner->name)
        ->assertSee('Pending Member')
        ->assertSee('Expired Member');

    // Editing a disabled member keeps modal open on validation errors (e.g., stale expected_version or disallowed role edit).
    $disabledModal = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id);

    DB::table('staff_profiles')
        ->where('membership_id', $teacherMembership->id)
        ->update(['updated_at' => now()->addSeconds(5)]);

    $disabledModal
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasErrors(['form.membership'])
        ->assertSet('showFormModal', true)
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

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
        ->toBe(['membership_disabled', 'membership_enabled']);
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
        ->assertSee("\$dispatch('".StaffFormModal::OPEN_EDIT_EVENT."', { membershipId: '{$teacherMembership->id}' })", false)
        ->assertSee("\$dispatch('".InvitationActionModal::OPEN_RESEND_EVENT."', { invitationId: '{$invitation->id}' })", false)
        ->assertSee("\$dispatch('".InvitationActionModal::OPEN_REVOKE_EVENT."', { invitationId: '{$invitation->id}' })", false)
        ->assertSee('data-test="invitation-action-modal"', false);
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
        $teacherMembership->staffProfile->joined_at = $baseJoined->copy()->addMinutes($index);
        $teacherMembership->staffProfile->save();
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

it('steps back to the last page when revoking the only row on the current page', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);

    for ($index = 1; $index <= 24; $index++) {
        createStaffMember($school, SchoolRole::Teacher);
    }

    $lastPageInvite = Invitation::factory()->for($school)->pending()->create([
        'name' => 'Last Page Invite',
        'role' => SchoolRole::Teacher,
        'invited_by' => $owner->id,
    ]);

    actInSchoolForStaff($owner, $school);

    $directory = Livewire::test(StaffIndex::class)
        ->call('gotoPage', 2)
        ->assertSee('Last Page Invite');

    Livewire::test(InvitationActionModal::class)
        ->call('revokeInvitation', $lastPageInvite->id)
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

    $directory
        ->dispatch(StaffFormModal::STAFF_CHANGED_EVENT)
        ->assertSet('paginators.page', 1)
        ->assertSee($owner->name);
});

it('fails closed when disabling a dual-role Teacher and Parent, isolates School B, keeps member visible under Disabled and Teacher filters, and re-enables cleanly in one click', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $owner] = createStaffMember($schoolA, SchoolRole::Owner);
    ['user' => $dualUser, 'membership' => $dualMembership] = createStaffMember(
        $schoolA,
        SchoolRole::Teacher,
        userAttributes: ['name' => 'Meera Dual'],
        staffProfileAttributes: ['staff_code' => 'STF-0042'],
    );
    ['membership' => $schoolBMembership] = createStaffMember(
        $schoolB,
        SchoolRole::Owner,
        existingUser: $dualUser,
        staffProfileAttributes: ['staff_code' => 'STF-0099'],
    );

    setPermissionsTeamId($schoolA->id);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');
    $dualUser->assignRole(SchoolRole::Parent->value);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');

    actInSchoolForStaff($owner, $schoolA);

    $modal = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $dualMembership->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee('Disable staff member')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    $dualMembership = $dualMembership->fresh('staffProfile');
    $schoolBMembership = $schoolBMembership->fresh('staffProfile');

    // Check School A permissions fail closed while Parent remains active and School B stays untouched.
    setPermissionsTeamId($schoolA->id);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');

    expect($dualMembership->isActive())->toBeTrue()
        ->and($dualMembership->staffProfile?->status)->toBe(MembershipStatus::Disabled)
        ->and($dualMembership->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($dualMembership->staffProfile?->disabled_at)->not->toBeNull()
        ->and($dualMembership->staffProfile?->staff_code)->toBe('STF-0042')
        ->and($dualUser->hasRole(SchoolRole::Teacher->value))->toBeFalse()
        ->and($dualUser->can('staff.view'))->toBeFalse()
        ->and($dualUser->hasRole(SchoolRole::Parent->value))->toBeTrue()
        ->and($dualUser->rolesForSchool($schoolA->id))->toBe([SchoolRole::Parent])
        ->and($schoolBMembership->isActive())->toBeTrue()
        ->and($schoolBMembership->staffProfile?->isActive())->toBeTrue()
        ->and($schoolBMembership->staffProfile?->staff_code)->toBe('STF-0099')
        ->and($schoolBMembership->staffProfile?->disabled_roles)->toBeNull()
        ->and($dualUser->staffRoleForSchool($schoolB->id))->toBe(SchoolRole::Owner);

    // Dual-role disabled staff stays visible under Disabled filter and Teacher role filter, displays Teacher badge, and remains searchable by STF code.
    Livewire::test(StaffIndex::class)
        ->set('statusFilter', MembershipStatus::Active->value)
        ->assertDontSee('Meera Dual')
        ->set('statusFilter', MembershipStatus::Disabled->value)
        ->set('roleFilter', SchoolRole::Teacher->value)
        ->assertSee('Meera Dual')
        ->assertSee('Teacher')
        ->assertSee('Disabled')
        ->set('search', 'STF-0042')
        ->assertSee('Meera Dual');

    $modal
        ->call('openEditModal', $dualMembership->id)
        ->assertSet('form.staff_code', 'STF-0042')
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showFormModal', false);

    $dualMembership = $dualMembership->fresh('staffProfile');
    setPermissionsTeamId($schoolA->id);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');

    expect($dualMembership->isActive())->toBeTrue()
        ->and($dualMembership->staffProfile?->isActive())->toBeTrue()
        ->and($dualMembership->staffProfile?->disabled_roles)->toBeNull()
        ->and($dualMembership->staffProfile?->disabled_at)->toBeNull()
        ->and($dualMembership->staffProfile?->staff_code)->toBe('STF-0042')
        ->and($dualUser->hasRole(SchoolRole::Teacher->value))->toBeTrue()
        ->and($dualUser->hasRole(SchoolRole::Parent->value))->toBeTrue()
        ->and($dualUser->rolesForSchool($schoolA->id))->toBe([SchoolRole::Teacher, SchoolRole::Parent]);
});

it('enforces authorization hierarchy on disabled staff via disabled_roles snapshot and protects the last active Owner', function () {
    $school = School::factory()->active()->create();

    ['user' => $owner, 'membership' => $ownerMembership] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin);
    ['membership' => $disabledOwnerMembership] = createStaffMember($school, SchoolRole::Owner, MembershipStatus::Disabled);
    ['user' => $disabledAdminUser, 'membership' => $disabledAdminMembership] = createStaffMember($school, SchoolRole::Admin, MembershipStatus::Disabled);
    ['user' => $disabledTeacherUser, 'membership' => $disabledTeacherMembership] = createStaffMember($school, SchoolRole::Teacher, MembershipStatus::Disabled);

    // Admin cannot update or re-enable a disabled Owner or peer Admin (resolved from disabled_roles).
    actInSchoolForStaff($admin, $school);

    expect($admin->can('update', $disabledOwnerMembership))->toBeFalse()
        ->and($admin->can('update', $disabledAdminMembership))->toBeFalse()
        ->and($admin->can('update', $disabledTeacherMembership))->toBeTrue();

    expect(fn () => app(UpdateStaff::class)->handle($admin, $disabledOwnerMembership, [
        'role' => SchoolRole::Owner->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledOwnerMembership->staffProfile->versionToken($disabledOwnerMembership->user, $disabledOwnerMembership),
    ]))->toThrow(AuthorizationException::class);
    expect(fn () => app(UpdateStaff::class)->handle($admin, $disabledAdminMembership, [
        'role' => SchoolRole::Admin->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledAdminMembership->staffProfile->versionToken($disabledAdminMembership->user, $disabledAdminMembership),
    ]))->toThrow(AuthorizationException::class);

    // Admin CAN re-enable a disabled Teacher.
    app(UpdateStaff::class)->handle($admin, $disabledTeacherMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledTeacherMembership->staffProfile->versionToken($disabledTeacherUser, $disabledTeacherMembership),
    ]);
    expect($disabledTeacherMembership->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue()
        ->and($disabledTeacherUser->fresh()?->staffRoleForSchool($school->id))->toBe(SchoolRole::Teacher);

    // Owner CAN update and re-enable a disabled Admin.
    actInSchoolForStaff($owner, $school);

    expect($owner->can('update', $disabledAdminMembership))->toBeTrue();
    app(UpdateStaff::class)->handle($owner, $disabledAdminMembership, [
        'role' => SchoolRole::Admin->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledAdminMembership->staffProfile->versionToken($disabledAdminUser, $disabledAdminMembership),
    ]);
    expect($disabledAdminMembership->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue()
        ->and($disabledAdminUser->fresh()?->staffRoleForSchool($school->id))->toBe(SchoolRole::Admin);

    // Owner cannot disable themselves when they are the last active Owner.
    expect(fn () => app(UpdateStaff::class)->handle($owner, $ownerMembership, [
        'name' => $owner->name,
        'email' => $owner->email,
        'role' => SchoolRole::Owner->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $ownerMembership->staffProfile->versionToken($ownerMembership->user, $ownerMembership),
    ]))->toThrow(AuthorizationException::class);

    // Owner cannot manage or re-enable another Owner (resolved from disabled_roles).
    expect($owner->can('update', $disabledOwnerMembership))->toBeFalse();
    expect(fn () => app(UpdateStaff::class)->handle($owner, $disabledOwnerMembership, [
        'role' => SchoolRole::Owner->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledOwnerMembership->staffProfile->versionToken($disabledOwnerMembership->user, $disabledOwnerMembership),
    ]))->toThrow(AuthorizationException::class);
});

it('allows InviteStaff and CreateStaff for active Parent-only memberships and promotes them on AcceptInvitation', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $existingTeacher] = createStaffMember($school, SchoolRole::Teacher);

    $parentUserOne = User::factory()->create([
        'name' => 'Asha Parent',
        'email' => 'asha.parent@school.in',
    ]);
    $parentMembershipOne = Membership::factory()->active()->for($school)->for($parentUserOne)->create();

    $parentUserTwo = User::factory()->create([
        'name' => 'Vikram Parent',
        'email' => 'vikram.parent@school.in',
    ]);
    $parentMembershipTwo = Membership::factory()->active()->for($school)->for($parentUserTwo)->create();

    $disabledParentUser = User::factory()->create([
        'name' => 'Disabled Parent',
        'email' => 'disabled.parent@school.in',
    ]);
    $disabledParentMembership = Membership::factory()->disabled()->for($school)->for($disabledParentUser)->create();

    setPermissionsTeamId($school->id);
    foreach ([$parentUserOne, $parentUserTwo, $disabledParentUser] as $user) {
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $user->assignRole(SchoolRole::Parent->value);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    actInSchoolForStaff($owner, $school);

    // Inviting an active Parent-only member succeeds via InviteStaff::handle.
    $invitationOne = app(InviteStaff::class)->handle($owner, [
        'name' => 'Asha Parent',
        'email' => 'asha.parent@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    $invitationTwo = app(InviteStaff::class)->handle($owner, [
        'name' => 'Vikram Parent',
        'email' => 'vikram.parent@school.in',
        'role' => SchoolRole::Accountant->value,
    ]);

    expect($invitationOne->isPending())->toBeTrue()
        ->and($invitationTwo->isPending())->toBeTrue();

    // Inviting a disabled Parent-only member (no staff_profile) succeeds via InviteStaff.
    $disabledParentInvite = app(InviteStaff::class)->handle($owner, [
        'name' => 'Disabled Parent',
        'email' => 'disabled.parent@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    expect($disabledParentInvite->isPending())->toBeTrue();

    // Accepting the staff invitation promotes the existing Parent-only membership cleanly.
    $rawTokenOne = null;
    $disabledParentToken = null;
    Notification::assertSentOnDemand(
        StaffInvitationNotification::class,
        function (StaffInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$rawTokenOne, &$disabledParentToken, $invitationOne, $disabledParentInvite): bool {
            $tokenHash = Invitation::hashToken($notification->rawToken);

            if ($tokenHash === $invitationOne->token_hash) {
                $rawTokenOne = $notification->rawToken;

                return true;
            }

            if ($tokenHash === $disabledParentInvite->token_hash) {
                $disabledParentToken = $notification->rawToken;

                return true;
            }

            return false;
        },
    );

    expect($rawTokenOne)->toBeString()
        ->and($disabledParentToken)->toBeString();

    $result = app(AcceptInvitation::class)->handle((string) $rawTokenOne, $parentUserOne);

    expect($result['membership']->id)->toBe($parentMembershipOne->id)
        ->and($result['membership']->isActive())->toBeTrue()
        ->and($result['membership']->staffProfile?->staff_code)->toBe('STF-0003')
        ->and($parentUserOne->rolesForSchool($school->id))->toBe([SchoolRole::Teacher, SchoolRole::Parent])
        ->and($invitationOne->fresh()?->isAccepted())->toBeTrue();

    // Accepting a staff invitation for a disabled Parent-only member (no staff_profile) activates them and creates a staff profile.
    $disabledResult = app(AcceptInvitation::class)->handle((string) $disabledParentToken, $disabledParentUser);

    expect($disabledResult['membership']->id)->toBe($disabledParentMembership->id)
        ->and($disabledResult['membership']->isActive())->toBeTrue()
        ->and($disabledResult['membership']->disabled_at)->toBeNull()
        ->and($disabledResult['membership']->staffProfile?->isActive())->toBeTrue()
        ->and($disabledResult['membership']->staffProfile?->staff_code)->not->toBeNull()
        ->and($disabledParentUser->rolesForSchool($school->id))->toBe([SchoolRole::Teacher, SchoolRole::Parent])
        ->and($disabledParentInvite->fresh()?->isAccepted())->toBeTrue();

    // Once promoted, inviting the same user again is rejected as already on staff.
    try {
        app(InviteStaff::class)->handle($owner, [
            'name' => 'Asha Parent',
            'email' => 'asha.parent@school.in',
            'role' => SchoolRole::Accountant->value,
        ]);
        test()->fail('Expected ValidationException after promotion.');
    } catch (ValidationException $e) {
        expect($e->errors()['email'])->toContain('Already on your staff.');
    }

    // Accepting a staff invitation when the user already holds a staff profile (active or disabled) is rejected.
    ['user' => $disabledFormerStaffUser, 'membership' => $disabledFormerStaffMembership] = createStaffMember(
        $school,
        SchoolRole::Teacher,
        MembershipStatus::Disabled,
    );

    [$existingStaffInvite, $existingStaffToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => $existingTeacher->name,
        'email' => $existingTeacher->email,
        'role' => SchoolRole::Accountant,
        'invited_by' => $owner->id,
    ]);
    [$disabledFormerStaffInvite, $disabledFormerStaffToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => $disabledFormerStaffUser->name,
        'email' => $disabledFormerStaffUser->email,
        'role' => SchoolRole::Accountant,
        'invited_by' => $owner->id,
    ]);

    expect(fn () => app(AcceptInvitation::class)->handle($existingStaffToken, $existingTeacher))
        ->toThrow(ValidationException::class);
    expect(fn () => app(AcceptInvitation::class)->handle($disabledFormerStaffToken, $disabledFormerStaffUser))
        ->toThrow(ValidationException::class);

    expect($existingStaffInvite->fresh()?->isAccepted())->toBeFalse()
        ->and($disabledFormerStaffInvite->fresh()?->isAccepted())->toBeFalse()
        ->and($disabledFormerStaffMembership->fresh('staffProfile')->isDisabled())->toBeTrue()
        ->and($disabledFormerStaffMembership->fresh('staffProfile')->staffProfile?->isDisabled())->toBeTrue()
        ->and($parentMembershipTwo->fresh()?->staffProfile)->toBeNull();
});

it('shows the in-app disable warning in the staff modal for single-role and dual-role staff', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $dualUser, 'membership' => $dualMembership] = createStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Kavita Dual']);
    ['membership' => $singleMembership] = createStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Rohan Single']);

    setPermissionsTeamId($school->id);
    $dualUser->unsetRelation('roles');
    $dualUser->assignRole(SchoolRole::Parent->value);

    actInSchoolForStaff($owner, $school);

    $component = Livewire::test(StaffFormModal::class);

    $component
        ->call('openEditModal', $singleMembership->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee('Disable staff member');

    $component
        ->call('openEditModal', $dualMembership->id)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->assertSeeHtml('data-test="disable-staff-warning"')
        ->assertSee('Disable staff member');
});

it('records non_staff_roles in membership_disabled audit and fails closed when UpdateStaff disables a dual-role staff member with parent role preserved', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $dualUser, 'membership' => $dualMembership] = createStaffMember($school, SchoolRole::Teacher);
    ['user' => $singleUser, 'membership' => $singleMembership] = createStaffMember($school, SchoolRole::Teacher);

    setPermissionsTeamId($school->id);
    $dualUser->unsetRelation('roles');
    $dualUser->assignRole(SchoolRole::Parent->value);

    actInSchoolForStaff($owner, $school);

    $disabledDual = app(UpdateStaff::class)->handle($owner, $dualMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $dualMembership->staffProfile->versionToken($dualUser, $dualMembership),
    ]);
    $disabledSingle = app(UpdateStaff::class)->handle($owner, $singleMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $singleMembership->staffProfile->versionToken($singleUser, $singleMembership),
    ]);

    expect($disabledDual->isActive())->toBeTrue()
        ->and($disabledDual->staffProfile?->isDisabled())->toBeTrue()
        ->and($disabledDual->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($dualUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and($disabledSingle->isDisabled())->toBeTrue()
        ->and($disabledSingle->staffProfile?->isDisabled())->toBeTrue()
        ->and($disabledSingle->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($singleUser->fresh()?->rolesForSchool($school->id))->toBe([]);

    $dualAudit = Activity::where('event', 'membership_disabled')
        ->where('subject_id', $dualMembership->id)
        ->first();
    $singleAudit = Activity::where('event', 'membership_disabled')
        ->where('subject_id', $singleMembership->id)
        ->first();

    expect($dualAudit)->not->toBeNull()
        ->and($dualAudit->properties->get('non_staff_roles'))->toBe(['Parent'])
        ->and($dualAudit->properties->get('removed_roles'))->toBe([SchoolRole::Teacher->value])
        ->and($singleAudit)->not->toBeNull()
        ->and($singleAudit->properties->has('non_staff_roles'))->toBeFalse()
        ->and($singleAudit->properties->get('removed_roles'))->toBe([SchoolRole::Teacher->value]);
});

it('restores team context and avoids redundant role queries when disabling via UpdateStaff', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $owner] = createStaffMember($schoolA, SchoolRole::Owner);
    ['user' => $targetUser, 'membership' => $targetMembership] = createStaffMember($schoolA, SchoolRole::Teacher);

    setPermissionsTeamId($schoolA->id);
    $targetUser->unsetRelation('roles');
    $targetUser->assignRole(SchoolRole::Student->value, SchoolRole::Parent->value);
    $expectedVersion = $targetMembership->staffProfile->versionToken($targetUser, $targetMembership);

    // Pre-warm current school context with a different Spatie team ID.
    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolB->id);

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(UpdateStaff::class)->handle($owner, $targetMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $expectedVersion,
    ]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $targetRoleSelects = array_filter(
        $queries,
        static fn (array $entry): bool => str_contains($entry['query'], 'model_has_roles')
            && str_starts_with(strtolower(ltrim($entry['query'])), 'select')
            && in_array($targetUser->id, $entry['bindings'], true),
    );

    // Bounded role reads across pre-lock auth, post-lock version check, and disable.
    expect(getPermissionsTeamId())->toBe($schoolB->id)
        ->and(count($targetRoleSelects))->toBeLessThanOrEqual(3)
        ->and($targetUser->fresh()->rolesForSchool($schoolA->id))->toBe([SchoolRole::Parent, SchoolRole::Student]);

    $audit = Activity::query()
        ->where('event', 'membership_disabled')
        ->where('subject_id', $targetMembership->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->properties->get('non_staff_roles'))->toBe([SchoolRole::Parent->value, SchoolRole::Student->value]);
});

it('excludes open parent invitations from staff directory, pending_invitations stat, and StaffIndex invitation actions', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);

    $guardian = Guardian::factory()->for($school)->create([
        'name' => 'Parent Invite Guardian',
        'email' => 'parent.portal@school.in',
        'mobile' => '9876543210',
    ]);
    $mobileGuardian = Guardian::factory()->for($school)->create([
        'name' => 'Mobile Activation Guardian',
        'email' => null,
        'mobile' => '9876543211',
    ]);
    $linkedParentUser = User::factory()->mobileOnly('+919876543212')->create();
    Membership::factory()->active()->for($school)->for($linkedParentUser)->create();
    setPermissionsTeamId($school->id);
    $linkedParentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    $recoveryGuardian = Guardian::factory()->for($school)->create([
        'user_id' => $linkedParentUser->id,
        'name' => 'Mobile Recovery Guardian',
        'email' => null,
        'mobile' => '9876543212',
    ]);

    CurrentSchool::set($school);

    $teacherInvite = Invitation::factory()->for($school)->pending()->create([
        'name' => 'Real Staff Invite',
        'email' => 'real.teacher@school.in',
        'role' => SchoolRole::Teacher,
        'guardian_id' => null,
        'invited_by' => $owner->id,
    ]);

    $parentEmailInvite = Invitation::factory()->for($school)->pending()->create([
        'name' => 'Parent Email Leak',
        'email' => 'parent.portal@school.in',
        'mobile' => '+919876543210',
        'role' => SchoolRole::Parent,
        'guardian_id' => $guardian->id,
        'invited_by' => $owner->id,
    ]);

    $mobileActivationInvite = Invitation::factory()->for($school)->pending()->create([
        'name' => 'Parent Mobile Activation Leak',
        'email' => null,
        'mobile' => '+919876543211',
        'role' => SchoolRole::Parent,
        'guardian_id' => $mobileGuardian->id,
        'invited_by' => $owner->id,
    ]);

    $mobileRecoveryInvite = Invitation::factory()->for($school)->pending()->create([
        'name' => 'Parent Mobile Recovery Leak',
        'email' => null,
        'mobile' => '+919876543212',
        'role' => SchoolRole::Parent,
        'guardian_id' => $recoveryGuardian->id,
        'invited_by' => $owner->id,
    ]);

    actInSchoolForStaff($owner, $school);

    $component = Livewire::test(StaffIndex::class)
        ->assertSee('Real Staff Invite')
        ->assertDontSee('Parent Email Leak')
        ->assertDontSee('Parent Mobile Activation Leak')
        ->assertDontSee('Parent Mobile Recovery Leak');

    expect($component->get('stats')['pending_invitations'])->toBe(1);

    $component
        ->set('statusFilter', 'pending')
        ->assertSee('Real Staff Invite')
        ->assertDontSee('Parent Email Leak')
        ->assertDontSee('Parent Mobile Activation Leak')
        ->assertDontSee('Parent Mobile Recovery Leak');

    expect(fn () => app(StaffDirectoryQuery::class)->paginate($school->id, '', SchoolRole::Parent, StaffStatusFilter::Pending, 1, 25))
        ->toThrow(InvalidArgumentException::class);

    foreach ([$parentEmailInvite, $mobileActivationInvite, $mobileRecoveryInvite] as $parentInvite) {
        Livewire::test(InvitationActionModal::class)
            ->call('resendInvitation', $parentInvite->id)
            ->assertNotFound();

        Livewire::test(InvitationActionModal::class)
            ->call('revokeInvitation', $parentInvite->id)
            ->assertNotFound();

        expect($parentInvite->fresh()?->isPending())->toBeTrue();
    }

    expect($teacherInvite->fresh()?->isPending())->toBeTrue();
});

it('blocks InviteStaff for disabled dual-role and single-role staff and restores role and staff_code via UpdateStaff', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $formerStaffUser, 'membership' => $formerStaffMembership] = createStaffMember(
        $school,
        SchoolRole::Teacher,
        userAttributes: [
            'name' => 'Meera Former',
            'email' => 'meera.former@school.in',
        ],
        staffProfileAttributes: ['staff_code' => 'STF-0042'],
    );
    ['user' => $disabledTeacherUser] = createStaffMember($school, SchoolRole::Teacher, MembershipStatus::Disabled, userAttributes: [
        'name' => 'Disabled Teacher',
        'email' => 'disabled.teacher@school.in',
    ]);

    setPermissionsTeamId($school->id);
    $formerStaffUser->unsetRelation('roles');
    $formerStaffUser->assignRole(SchoolRole::Parent->value);
    $formerStaffUser->unsetRelation('roles');

    actInSchoolForStaff($owner, $school);

    // Disable dual-role staff: keeps Parent role live and preserves STF-0042 in disabled staff_profile.
    app(UpdateStaff::class)->handle($owner, $formerStaffMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $formerStaffMembership->staffProfile->versionToken($formerStaffUser, $formerStaffMembership),
    ]);
    expect($formerStaffUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and($formerStaffMembership->fresh('staffProfile')->staffProfile?->staff_code)->toBe('STF-0042')
        ->and($formerStaffMembership->fresh('staffProfile')->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value]);

    // Both disabled dual-role staff and disabled single-role staff direct InviteStaff to re-enable instead.
    foreach ([$formerStaffUser->email, $disabledTeacherUser->email] as $disabledEmail) {
        try {
            app(InviteStaff::class)->handle($owner, [
                'name' => 'Disabled Staff',
                'email' => $disabledEmail,
                'role' => SchoolRole::Teacher,
            ]);
            test()->fail("Expected ValidationException for disabled staff email {$disabledEmail}.");
        } catch (ValidationException $e) {
            expect($e->errors()['email'])->toContain('This person was disabled. Re-enable them instead.');
        }
    }

    // Re-enabling works using the fresh version token, restoring Teacher alongside Parent and preserving STF-0042.
    $disabledFormerFresh = $formerStaffMembership->fresh('staffProfile');
    app(UpdateStaff::class)->handle($owner, $disabledFormerFresh, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledFormerFresh->staffProfile->versionToken($formerStaffUser, $disabledFormerFresh),
    ]);

    $formerStaffMembership = $formerStaffMembership->fresh('staffProfile');

    expect($formerStaffMembership->isActive())->toBeTrue()
        ->and($formerStaffMembership->staffProfile?->isActive())->toBeTrue()
        ->and($formerStaffMembership->staffProfile?->disabled_roles)->toBeNull()
        ->and($formerStaffMembership->staffProfile?->staff_code)->toBe('STF-0042')
        ->and($formerStaffUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Teacher, SchoolRole::Parent]);
});

it('rejects InviteStaff colliding with pending or expired Parent invitations without revoking them', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    $guardianPending = Guardian::factory()->for($school)->create(['email' => 'pending.parent@school.in']);
    $guardianExpired = Guardian::factory()->for($school)->create(['email' => 'expired.parent@school.in']);

    $pendingParentInvite = Invitation::factory()->for($school)->create([
        'guardian_id' => $guardianPending->id,
        'email' => 'pending.parent@school.in',
        'role' => SchoolRole::Parent,
        'invited_by' => $owner->id,
        'expires_at' => now()->addDays(5),
    ]);

    $expiredParentInvite = Invitation::factory()->for($school)->expired()->create([
        'guardian_id' => $guardianExpired->id,
        'email' => 'expired.parent@school.in',
        'role' => SchoolRole::Parent,
        'invited_by' => $owner->id,
    ]);

    actInSchoolForStaff($owner, $school);

    foreach (['pending.parent@school.in', 'expired.parent@school.in'] as $email) {
        try {
            app(InviteStaff::class)->handle($owner, [
                'name' => 'Parent Email',
                'email' => $email,
                'role' => SchoolRole::Teacher,
            ]);
            test()->fail("Expected ValidationException for {$email}");
        } catch (ValidationException $e) {
            expect($e->errors()['email'][0] ?? '')->toContain('Parent portal invitation');
        }
    }

    expect($pendingParentInvite->fresh()?->isPending())->toBeTrue()
        ->and($expiredParentInvite->fresh()?->isRevoked())->toBeFalse();
});

it('renders a blank Select role placeholder in create mode and rejects submitting without picking a role', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);

    actInSchoolForStaff($owner, $school);

    $modal = Livewire::test(StaffFormModal::class)
        ->call('openCreateModal');

    expect($modal->html())->toMatch('/value=""[^>]*>\s*Select role\s*<\/option>/');

    $modal
        ->set('form.name', 'Unselected Role User')
        ->set('form.email', 'norole@school.in')
        ->call('save')
        ->assertHasErrors(['form.role']);

    expect(Invitation::where('email', 'norole@school.in')->exists())->toBeFalse();
});

it('handles malformed IDs, formatted mobile search, and unauthorized showFormModal tampering cleanly', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher] = createStaffMember($school, SchoolRole::Teacher, userAttributes: [
        'name' => 'Mobile Match Teacher',
        'mobile' => '+919876543210',
    ]);

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffIndex::class)
        ->set('search', '98765 43210')
        ->assertSee('Mobile Match Teacher');

    foreach (['confirmResendInvitation', 'resendInvitation', 'confirmRevokeInvitation', 'revokeInvitation'] as $method) {
        Livewire::test(InvitationActionModal::class)->call($method, 'not-a-ulid')->assertNotFound();
        Livewire::test(InvitationActionModal::class)->call($method, ['tampered'])->assertNotFound();
    }

    Livewire::test(StaffFormModal::class)->call('openEditModal', 'not-a-ulid')->assertNotFound();
    Livewire::test(StaffFormModal::class)->call('openEditModal', ['tampered'])->assertNotFound();

    actInSchoolForStaff($teacher, $school);

    Livewire::test(StaffIndex::class)->assertForbidden();
    Livewire::test(StaffFormModal::class)->assertForbidden();
    Livewire::test(InvitationActionModal::class)->assertForbidden();
});

it('blocks role mutation events when UpdateStaff employment validation fails and rejects suspended schools', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['membership' => $teacherA] = createStaffMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0010']);
    ['membership' => $teacherB] = createStaffMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-0020']);

    actInSchoolForStaff($owner, $school);

    $eventsFired = [];
    Event::listen(
        [RoleAttachedEvent::class, RoleDetachedEvent::class],
        static function (object $event) use (&$eventsFired): void {
            $eventsFired[] = $event::class;
        },
    );

    // Duplicate staff_code + role change must fail before attaching/detaching roles.
    expect(fn () => app(UpdateStaff::class)->handle($owner, $teacherB, [
        'role' => SchoolRole::Accountant->value,
        'staff_code' => 'STF-0010',
        'joined_at' => '2024-06-10',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $teacherB->staffProfile->versionToken($teacherB->user, $teacherB),
    ]))->toThrow(ValidationException::class);

    // ISO timestamp with offset must be rejected by strict date_format:Y-m-d.
    expect(fn () => app(UpdateStaff::class)->handle($owner, $teacherB, [
        'role' => SchoolRole::Teacher->value,
        'staff_code' => 'STF-0020',
        'joined_at' => '2024-06-10T23:00:00Z',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $teacherB->staffProfile->versionToken($teacherB->user, $teacherB),
    ]))->toThrow(ValidationException::class);

    expect($eventsFired)->toBe([])
        ->and($teacherB->fresh('staffProfile')->staffRole())->toBe(SchoolRole::Teacher)
        ->and($teacherA->fresh('staffProfile')->staffProfile?->staff_code)->toBe('STF-0010');

    // Suspended school rejects staff mutations.
    $school->status = SchoolStatus::Suspended;
    $school->save();
    CurrentSchool::set($school->fresh());

    expect(fn () => app(InviteStaff::class)->handle($owner, [
        'name' => 'Suspended Invitee',
        'email' => 'suspended@school.in',
        'role' => SchoolRole::Teacher,
    ]))
        ->toThrow(AuthorizationException::class);
});

it('executes a bounded number of queries on StaffIndex with active, disabled, dual-role staff and invitations', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);

    for ($i = 0; $i < 10; $i++) {
        createStaffMember($school, SchoolRole::Teacher);
        createStaffMember($school, SchoolRole::Accountant, MembershipStatus::Disabled);
        Invitation::factory()->for($school)->create([
            'role' => SchoolRole::Teacher,
            'invited_by' => $owner->id,
            'expires_at' => now()->addDays(5),
        ]);
    }

    actInSchoolForStaff($owner, $school);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(StaffIndex::class)->assertOk();
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThanOrEqual(15);
});

it('renders the staff modal with client-side status state and resets stale edit state on openCreateModal', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin);
    ['membership' => $teacher] = createStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Existing Teacher']);

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffIndex::class)
        ->assertSeeHtml('wire:click="$dispatch(\''.StaffFormModal::OPEN_INVITE_EVENT.'\')"')
        ->assertSeeHtml('data-test="staff-form-modal"')
        ->assertDontSeeHtml('data-test="staff-name-input"')
        ->assertDontSeeHtml('data-test="staff-email-input"')
        ->assertDontSeeHtml('data-test="staff-role-select"')
        ->assertDontSeeHtml('data-flux-modal-trigger')
        ->assertDontSeeHtml('staff-invite-open');

    $component = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacher->id)
        ->assertSeeHtml('data-test="staff-code-input"')
        ->call('openCreateModal')
        ->assertSet('editingId', null)
        ->assertSet('showFormModal', true)
        ->assertSet('form.name', '')
        ->assertSet('form.email', '')
        ->assertSet('form.role', '')
        ->assertDontSeeHtml('data-test="staff-code-input"')
        ->assertDontSeeHtml('openCreate()')
        ->assertDontSeeHtml('staff-modal-create-ready')
        ->assertSeeHtml('wire:submit="save"');

    expect($component->html())->toMatch('/data-test="staff-role-select"[\s\S]*value=""[^>]*>\s*Select role\s*<\/option>/');

    $component
        ->set('form.name', 'Meera Joshi')
        ->set('form.email', 'meera.shared@school.in')
        ->set('form.role', SchoolRole::Teacher->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null)
        ->assertSet('showFormModal', false)
        ->assertSet('form.name', '')
        ->assertSet('form.email', '')
        ->assertSet('form.role', '')
        ->assertDispatched(StaffFormModal::STAFF_CHANGED_EVENT);

    Livewire::test(StaffIndex::class)->assertSee('Meera Joshi');

    expect(Invitation::where('email', 'meera.shared@school.in')->exists())->toBeTrue()
        ->and($teacher->fresh('staffProfile')->staffRole())->toBe(SchoolRole::Teacher);

    actInSchoolForStaff($admin, $school);

    Livewire::test(StaffFormModal::class)
        ->call('openCreateModal')
        ->set('form.name', 'Blocked Admin')
        ->set('form.email', 'blocked.admin@school.in')
        ->set('form.role', SchoolRole::Admin->value)
        ->call('save')
        ->assertHasErrors(['form.role']);

    expect(Invitation::where('email', 'blocked.admin@school.in')->exists())->toBeFalse();
});

it('changes staff role via UpdateStaff while preserving non-staff and other-school roles and restoring team context', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['user' => $owner] = createStaffMember($schoolA, SchoolRole::Owner);
    ['user' => $targetUser, 'membership' => $targetMembership] = createStaffMember($schoolA, SchoolRole::Teacher);

    setPermissionsTeamId($schoolA->id);
    $targetUser->unsetRelation('roles');
    $targetUser->assignRole(SchoolRole::Parent->value);

    createStaffMember($schoolB, SchoolRole::Owner, existingUser: $targetUser);

    // Compute token with target school context before switching team ID.
    $expectedVersion = TenantPermissions::runForSchool(
        $schoolA->id,
        [$targetUser],
        static fn (): string => $targetMembership->staffProfile->versionToken($targetUser, $targetMembership),
        alwaysClearRelations: true,
    );

    // Simulate a caller running under a different Spatie team context than CurrentSchool.
    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolB->id);

    $updated = app(UpdateStaff::class)->handle($owner, $targetMembership, [
        'role' => '  '.SchoolRole::Accountant->value.'  ',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $expectedVersion,
    ]);

    expect(getPermissionsTeamId())->toBe($schoolB->id)
        ->and($updated->id)->toBe($targetMembership->id)
        ->and($targetUser->fresh()->rolesForSchool($schoolA->id))->toBe([SchoolRole::Accountant, SchoolRole::Parent])
        ->and($targetUser->fresh()->rolesForSchool($schoolB->id))->toBe([SchoolRole::Owner]);

    $audit = Activity::query()
        ->where('log_name', 'staff')
        ->where('event', 'role_changed')
        ->where('subject_id', $targetMembership->id)
        ->latest('created_at')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->properties['old_role'])->toBe(SchoolRole::Teacher->value)
        ->and($audit->properties['new_role'])->toBe(SchoolRole::Accountant->value);
});

it('cleans up extra staff roles in UpdateStaff when target matches highest role and skips no-op single role', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $targetUser, 'membership' => $targetMembership] = createStaffMember($school, SchoolRole::Accountant);

    setPermissionsTeamId($school->id);
    $targetUser->unsetRelation('roles');
    $targetUser->assignRole(SchoolRole::Teacher->value);

    actInSchoolForStaff($owner, $school);

    app(UpdateStaff::class)->handle($owner, $targetMembership, [
        'role' => SchoolRole::Accountant->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $targetMembership->staffProfile->versionToken($targetUser, $targetMembership),
    ]);

    expect($targetUser->fresh()->rolesForSchool($school->id))->toBe([SchoolRole::Accountant])
        ->and(Activity::query()->where('log_name', 'staff')->where('event', 'role_changed')->where('subject_id', $targetMembership->id)->count())->toBe(1);

    // Repeating with the exact single staff role is a true no-op.
    $refreshed = $targetMembership->fresh('staffProfile');
    app(UpdateStaff::class)->handle($owner, $refreshed, [
        'role' => SchoolRole::Accountant->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $refreshed->staffProfile->versionToken($targetUser->fresh(), $refreshed),
    ]);

    expect(Activity::query()->where('log_name', 'staff')->where('event', 'role_changed')->where('subject_id', $targetMembership->id)->count())->toBe(1);
});

it('rejects UpdateStaff role edits for disabled membership, disabled staff profile, mismatched user_id, and unassignable roles', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $otherUser] = createStaffMember($school, SchoolRole::Teacher);
    ['user' => $disabledUser, 'membership' => $disabledMembership] = createStaffMember($school, SchoolRole::Teacher, MembershipStatus::Disabled);
    ['user' => $activeUser, 'membership' => $activeMembership] = createStaffMember($school, SchoolRole::Teacher);

    actInSchoolForStaff($owner, $school);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $disabledMembership, [
        'role' => SchoolRole::Accountant->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledMembership->staffProfile->versionToken($disabledUser, $disabledMembership),
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $activeMembership, [
        'role' => SchoolRole::Owner->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $activeMembership->staffProfile->versionToken($activeUser, $activeMembership),
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $activeMembership, [
        'role' => SchoolRole::Parent->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $activeMembership->staffProfile->versionToken($activeUser, $activeMembership),
    ]))->toThrow(ValidationException::class);

    // Stale/mutated in-memory user_id mismatch must fail closed without updating the DB row.
    ['user' => $freshUser, 'membership' => $freshMembership] = createStaffMember($school, SchoolRole::Teacher);
    $freshMembership->user_id = $otherUser->id;

    expect(fn () => app(UpdateStaff::class)->handle($owner, $freshMembership, [
        'role' => SchoolRole::Accountant->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $freshMembership->staffProfile->versionToken($freshUser, $freshMembership),
    ]))->toThrow(ModelNotFoundException::class);
});

it('fails closed in staffRoleRules when assignableRoles is empty', function () {
    $helper = new class
    {
        use StaffValidationRules;

        /**
         * @return array<int, mixed>
         */
        public function rulesForEmpty(): array
        {
            return $this->staffRoleRules([]);
        }
    };

    foreach (SchoolRole::cases() as $role) {
        $validator = Validator::make(
            ['role' => $role->value],
            ['role' => $helper->rulesForEmpty()],
        );

        expect($validator->fails())->toBeTrue();
    }
});

it('checks email max before format and explains the role rejection when no roles are assignable', function () {
    $helper = new class
    {
        use StaffValidationRules;

        /** @return array<string, array<int, mixed>> */
        public function rules(): array
        {
            return $this->staffRules(assignableRoles: [], isCreating: true);
        }

        /** @return array<string, string> */
        public function messages(): array
        {
            return $this->staffValidationMessages();
        }
    };

    $validator = Validator::make(
        [
            'name' => 'Test User',
            'email' => str_repeat('a', 260),
            'role' => SchoolRole::Teacher->value,
        ],
        $helper->rules(),
        $helper->messages(),
    );

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('email'))->toBe('The email address may not exceed 255 characters.')
        ->and($validator->errors()->first('role'))->toBe('You are not allowed to assign the selected role.');
});

it('restores prior Spatie team context and logs the restored role on re-enabling via UpdateStaff', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $disabledTeacher, 'membership' => $disabledMembership] = createStaffMember($school, SchoolRole::Teacher, MembershipStatus::Disabled);

    CurrentSchool::set($school);
    setPermissionsTeamId($otherSchool->id);

    app(UpdateStaff::class)->handle($owner, $disabledMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledMembership->staffProfile->versionToken($disabledTeacher, $disabledMembership),
    ]);

    expect(getPermissionsTeamId())->toBe($otherSchool->id)
        ->and($disabledMembership->fresh('staffProfile')->isActive())->toBeTrue()
        ->and($disabledMembership->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue()
        ->and($disabledTeacher->fresh()?->staffRoleForSchool($school->id))->toBe(SchoolRole::Teacher);

    $audit = Activity::query()
        ->where('log_name', 'staff')
        ->where('event', 'membership_enabled')
        ->where('subject_id', $disabledMembership->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->properties->get('role'))->toBe(SchoolRole::Teacher->value)
        ->and($audit?->properties->get('restored_roles'))->toBe([SchoolRole::Teacher->value]);
});

it('reactivates a disabled membership when its staff profile is already active on UpdateStaff', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $targetUser, 'membership' => $membership] = createStaffMember($school, SchoolRole::Teacher);

    actInSchoolForStaff($owner, $school);

    $membership->disable();
    $desynced = $membership->fresh('staffProfile');

    app(UpdateStaff::class)->handle($owner, $desynced, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $desynced->staffProfile->versionToken($targetUser, $desynced),
    ]);

    expect($membership->fresh()->isActive())->toBeTrue()
        ->and($membership->fresh()->disabled_at)->toBeNull();

    $audit = Activity::query()
        ->where('log_name', 'staff')
        ->where('event', 'membership_enabled')
        ->where('subject_id', $membership->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->properties->get('role'))->toBe(SchoolRole::Teacher->value)
        ->and($audit?->properties->get('restored_roles'))->toBe([]);
});

it('rejects pre-1900 joined_at, missing expected_version, and non-string role or tampered employment fields on disabled staff in UpdateStaff', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $activeUser, 'membership' => $activeMembership] = createStaffMember($school, SchoolRole::Teacher);
    ['user' => $disabledUser, 'membership' => $disabledMembership] = createStaffMember($school, SchoolRole::Teacher, MembershipStatus::Disabled, staffProfileAttributes: [
        'staff_code' => 'STF-0500',
        'joined_at' => '2024-01-15',
    ]);

    actInSchoolForStaff($owner, $school);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $activeMembership, [
        'joined_at' => '1970-01-01',
        'status' => MembershipStatus::Active->value,
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $activeMembership, [
        'joined_at' => '1899-12-31',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $activeMembership->staffProfile->versionToken($activeUser, $activeMembership),
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $disabledMembership, [
        'role' => ['Admin'],
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledMembership->staffProfile->versionToken($disabledUser, $disabledMembership),
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $disabledMembership, [
        'staff_code' => 'STF-0999',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledMembership->staffProfile->versionToken($disabledUser, $disabledMembership),
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UpdateStaff::class)->handle($owner, $disabledMembership, [
        'joined_at' => '2024-02-01',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $disabledMembership->staffProfile->versionToken($disabledUser, $disabledMembership),
    ]))->toThrow(ValidationException::class);

    expect($disabledMembership->fresh('staffProfile')->staffProfile?->isDisabled())->toBeTrue();
});

it('restores prior Spatie team context, collapses duplicate staff roles, skips duplicate staff_profiles update, and heals desynced membership in UpdateStaff', function () {
    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $multiRoleUser, 'membership' => $multiRoleMembership] = createStaffMember($school, SchoolRole::Accountant, staffProfileAttributes: ['staff_code' => 'STF-0100']);

    setPermissionsTeamId($school->id);
    $multiRoleUser->unsetRelation('roles');
    $multiRoleUser->assignRole(SchoolRole::Teacher->value);
    $multiVersion = $multiRoleMembership->staffProfile->versionToken($multiRoleUser, $multiRoleMembership);

    // Run outside the active school's Spatie team context and change role + staff_code together.
    CurrentSchool::set($school);
    setPermissionsTeamId($otherSchool->id);

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(UpdateStaff::class)->handle($owner, $multiRoleMembership, [
        'role' => SchoolRole::Accountant->value,
        'staff_code' => 'STF-0200',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $multiVersion,
    ]);
    $profileUpdates = array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => preg_match('/^update\s+[`"]?staff_profiles[`"]?\b/i', ltrim($entry['query'])) === 1,
    );
    DB::disableQueryLog();

    expect(getPermissionsTeamId())->toBe($otherSchool->id)
        ->and($multiRoleUser->fresh()->rolesForSchool($school->id))->toBe([SchoolRole::Accountant])
        ->and($multiRoleMembership->fresh('staffProfile')->staffProfile?->staff_code)->toBe('STF-0200')
        ->and(count($profileUpdates))->toBe(1);

    // Desynced row (active staff profile + disabled membership) is reactivated when updating with active status.
    ['user' => $desyncedUser, 'membership' => $desyncedMembership] = createStaffMember($school, SchoolRole::Teacher);
    $desyncedMembership->disable();
    $desyncedFresh = $desyncedMembership->fresh('staffProfile');

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    app(UpdateStaff::class)->handle($owner, $desyncedFresh, [
        'status' => MembershipStatus::Active->value,
        'expected_version' => $desyncedFresh->staffProfile->versionToken($desyncedUser, $desyncedFresh),
    ]);

    expect($desyncedMembership->fresh()->isActive())->toBeTrue();
});

it('skips no-op role updates and enforces anti-escalation and sole-owner guards via UpdateStaff', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner, 'membership' => $ownerMembership] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $secondOwner, 'membership' => $secondOwnerMembership] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);

    actInSchoolForStaff($owner, $school);

    // No-op update with identical role emits no role_changed event.
    app(UpdateStaff::class)->handle($owner, $teacherMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $teacherMembership->staffProfile->versionToken($teacher, $teacherMembership),
    ]);
    expect(Activity::query()->where('event', 'role_changed')->where('subject_id', $teacherMembership->id)->count())->toBe(0);

    // Two active Owners cannot demote each other via UpdateStaff hierarchy rules.
    expect(fn () => app(UpdateStaff::class)->handle($owner, $secondOwnerMembership, [
        'role' => SchoolRole::Admin->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $secondOwnerMembership->staffProfile->versionToken($secondOwner, $secondOwnerMembership),
    ]))->toThrow(AuthorizationException::class);

    expect($ownerMembership->fresh('staffProfile')->staffProfile?->isActive())->toBeTrue();
});

it('handles stale invitations with a toast for authorized managers while keeping 403 for hierarchy violations', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $admin] = createStaffMember($school, SchoolRole::Admin);

    $revokedTeacherInvite = Invitation::factory()->for($school)->revoked()->create([
        'role' => SchoolRole::Teacher,
        'invited_by' => $owner->id,
    ]);
    $acceptedTeacherInvite = Invitation::factory()->for($school)->accepted()->create([
        'role' => SchoolRole::Teacher,
        'invited_by' => $owner->id,
    ]);
    $revokedAdminInvite = Invitation::factory()->for($school)->revoked()->create([
        'role' => SchoolRole::Admin,
        'invited_by' => $owner->id,
    ]);

    actInSchoolForStaff($owner, $school);

    foreach ([$revokedTeacherInvite, $acceptedTeacherInvite] as $staleInvitation) {
        foreach (['confirmResendInvitation', 'resendInvitation', 'confirmRevokeInvitation', 'revokeInvitation'] as $method) {
            Livewire::test(InvitationActionModal::class)
                ->call($method, $staleInvitation->id)
                ->assertOk()
                ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This invitation is no longer available.');
        }
    }

    expect($revokedTeacherInvite->fresh()->isRevoked())->toBeTrue()
        ->and($acceptedTeacherInvite->fresh()->isAccepted())->toBeTrue();
    Notification::assertNothingSent();

    // Concurrent deletion after authorization must toast instead of failing with 404.
    $openTeacherInvite = Invitation::factory()->for($school)->pending()->create([
        'role' => SchoolRole::Teacher,
        'invited_by' => $owner->id,
    ]);

    app()->instance(RevokeInvitation::class, new class extends RevokeInvitation
    {
        public function handle(User $actor, Invitation $invitation): Invitation
        {
            throw (new ModelNotFoundException)->setModel(Invitation::class, [$invitation->id]);
        }
    });

    Livewire::test(InvitationActionModal::class)
        ->call('revokeInvitation', $openTeacherInvite->id)
        ->assertOk()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This invitation is no longer available.');

    app()->forgetInstance(RevokeInvitation::class);

    // Concurrent close (revoked between authorizeInvitationAction and action lock) must toast for authorized actors.
    app()->instance(RevokeInvitation::class, new class extends RevokeInvitation
    {
        public function handle(User $actor, Invitation $invitation): Invitation
        {
            $invitation->revoke();

            throw new AuthorizationException;
        }
    });

    Livewire::test(InvitationActionModal::class)
        ->call('revokeInvitation', $openTeacherInvite->id)
        ->assertOk()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'This invitation is no longer available.');

    app()->forgetInstance(RevokeInvitation::class);

    // Admins targeting an already-revoked Admin invitation must still receive 403.
    actInSchoolForStaff($admin, $school);

    foreach (['confirmResendInvitation', 'resendInvitation', 'confirmRevokeInvitation', 'revokeInvitation'] as $method) {
        Livewire::test(InvitationActionModal::class)
            ->call($method, $revokedAdminInvite->id)
            ->assertForbidden();
    }
});

it('short-circuits rowActions, omits the staff modal, and blocks tampered modal opens for StaffView-only users', function () {
    $this->seed(PermissionSeeder::class);

    $school = School::factory()->active()->create();
    createStaffMember($school, SchoolRole::Owner);
    ['user' => $viewer] = createStaffMember($school, SchoolRole::Teacher);
    Invitation::factory()->for($school)->pending()->create(['role' => SchoolRole::Teacher]);

    actInSchoolForStaff($viewer, $school);
    $viewer->givePermissionTo(SchoolPermission::StaffView->value);
    $viewer->unsetRelation('permissions');

    Livewire::test(StaffIndex::class)
        ->assertOk()
        ->assertSet('canCreate', false)
        ->assertSet('canManageStaff', false)
        ->assertSet('canManageInvitations', false)
        ->assertSet('rowActions', [])
        ->assertSet('canActOnRows', false)
        ->assertDontSeeHtml('data-test="staff-form-modal"');

    Livewire::test(StaffFormModal::class)
        ->set('showFormModal', true)
        ->assertSet('showFormModal', false);

    $this->get(route('staff.index', $school))
        ->assertOk()
        ->assertDontSee('data-test="staff-form-modal"', false)
        ->assertDontSee('data-test="invitation-action-modal"', false);
});

it('ignores dirty role edits when disabling an active staff member', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->set('form.role', SchoolRole::Accountant->value)
        ->set('form.status', MembershipStatus::Disabled->value)
        ->call('save')
        ->assertHasNoErrors();

    $disabledProfile = $teacherMembership->fresh('staffProfile')->staffProfile;

    expect($disabledProfile?->isDisabled())->toBeTrue()
        ->and($disabledProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value]);

    // Direct action call with an unassignable dirty role while disabling must still disable cleanly without changing roles.
    ['membership' => $otherTeacher] = createStaffMember($school, SchoolRole::Teacher);

    $updated = app(UpdateStaff::class)->handle($owner, $otherTeacher, [
        'role' => SchoolRole::Owner->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $otherTeacher->staffProfile->versionToken($otherTeacher->user, $otherTeacher),
    ]);

    expect($updated->staffProfile?->isDisabled())->toBeTrue()
        ->and($updated->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value]);
});

it('validates StaffDirectoryQuery boundaries, normalizes leading-zero mobile search, slices across sources without UNION ALL, and scopes roles to the requested school', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    ['membership' => $ownerA] = createStaffMember(
        $schoolA,
        SchoolRole::Owner,
        userAttributes: ['name' => 'Alpha Owner', 'mobile' => '+919876543210'],
        staffProfileAttributes: ['joined_at' => now()->subDays(10)],
    );
    ['user' => $teacherAUser, 'membership' => $teacherA] = createStaffMember(
        $schoolA,
        SchoolRole::Teacher,
        userAttributes: ['name' => 'Beta Teacher', 'mobile' => '+919876543211'],
        staffProfileAttributes: ['joined_at' => now()->subDays(5)],
    );
    createStaffMember($schoolB, SchoolRole::Owner, existingUser: $teacherAUser);

    CurrentSchool::set($schoolA);
    $invite1 = Invitation::factory()->for($schoolA)->pending()->create([
        'name' => 'Invite Latest',
        'mobile' => '+919876543212',
        'role' => SchoolRole::Teacher,
        'created_at' => now()->subMinutes(1),
    ]);
    $invite2 = Invitation::factory()->for($schoolA)->pending()->create([
        'name' => 'Invite Middle',
        'mobile' => '+919876543213',
        'role' => SchoolRole::Accountant,
        'created_at' => now()->subMinutes(2),
    ]);
    $invite3 = Invitation::factory()->for($schoolA)->pending()->create([
        'name' => 'Invite Oldest',
        'mobile' => '+919876543214',
        'role' => SchoolRole::Teacher,
        'created_at' => now()->subMinutes(3),
    ]);

    $query = app(StaffDirectoryQuery::class);

    expect(fn () => $query->paginate($schoolA->id, '', null, null, 1, 0))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $query->paginate($schoolA->id, '', SchoolRole::Parent, null, 1, 25))
        ->toThrow(InvalidArgumentException::class);

    // Cross-boundary pagination preserves memberships (joined_at ASC) followed by open invitations (created_at DESC).
    $page1 = $query->paginate($schoolA->id, '', null, null, 1, 3);
    $page2 = $query->paginate($schoolA->id, '', null, null, 2, 3);

    expect(array_column($page1->items(), 'key'))->toBe([
        'membership-'.$ownerA->id,
        'membership-'.$teacherA->id,
        'invitation-'.$invite1->id,
    ])->and(array_column($page2->items(), 'key'))->toBe([
        'invitation-'.$invite2->id,
        'invitation-'.$invite3->id,
    ]);

    // Leading-zero Indian mobile input matches stored +91 format.
    $mobileMatch = $query->paginate($schoolA->id, '09876543210', null, null, 1, 25);
    expect(array_column($mobileMatch->items(), 'key'))->toBe(['membership-'.$ownerA->id]);

    // When Spatie's global team points to another school, paginate() still resolves School A's role without leaking relations.
    setPermissionsTeamId($schoolB->id);
    $crossTeamPage = $query->paginate($schoolA->id, '', null, null, 1, 25);
    $teacherRow = collect($crossTeamPage->items())->firstWhere('key', 'membership-'.$teacherA->id);

    expect($teacherRow)->not->toBeNull()
        ->and($teacherRow['role'])->toBe(SchoolRole::Teacher)
        ->and($teacherRow['membership']?->user->relationLoaded('roles'))->toBeFalse()
        ->and(getPermissionsTeamId())->toBe($schoolB->id);

    // findStaffMembershipOrFail() scopes roles to $schoolId, ensures 'id' is included, and rejects disallowed columns.
    $resolved = $query->findStaffMembershipOrFail($schoolA->id, $teacherA->id, ['name']);
    expect($resolved->user)->not->toBeNull()
        ->and($resolved->user->name)->toBe('Beta Teacher')
        ->and($resolved->user->roles->pluck('name')->all())->toBe([SchoolRole::Teacher->value])
        ->and(getPermissionsTeamId())->toBe($schoolB->id);

    expect(fn () => $query->findStaffMembershipOrFail($schoolA->id, $teacherA->id, ['password']))
        ->toThrow(InvalidArgumentException::class);
});

it('accepts 101-255 char invitation names, rejects control characters, enforces combined daily send cap, and renders reactive disabled date picker', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher);

    actInSchoolForStaff($owner, $school);

    // B-1: 255-char name saves without MySQL VARCHAR(100) overflow.
    $longName = str_repeat('A', 255);
    $longInvite = app(InviteStaff::class)->handle($owner, [
        'name' => $longName,
        'email' => 'long.name@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    expect($longInvite->name)->toBe($longName);

    // S-8: control characters and >255 chars fail validation.
    expect(fn () => app(InviteStaff::class)->handle($owner, [
        'name' => "Bad\nName",
        'email' => 'ctrl@school.in',
        'role' => SchoolRole::Teacher,
    ]))
        ->toThrow(ValidationException::class);
    expect(fn () => app(InviteStaff::class)->handle($owner, [
        'name' => str_repeat('B', 256),
        'email' => 'too.long@school.in',
        'role' => SchoolRole::Teacher,
    ]))
        ->toThrow(ValidationException::class);

    // S-2: combined staff daily send cap blocks resends and new creates once creates + resends hit limit.
    config()->set('invitations.staff_daily_send_limit', 2);
    $secondInvite = app(InviteStaff::class)->handle($owner, [
        'name' => 'Second Invite',
        'email' => 'second.cap@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    $secondInvite->forceFill(['last_sent_at' => now()->subMinutes(5)])->save();

    expect(fn () => app(ResendInvitation::class)->handle($owner, $secondInvite->fresh()))
        ->toThrow(ValidationException::class);
    expect(fn () => app(InviteStaff::class)->handle($owner, [
        'name' => 'Third Invite',
        'email' => 'third.cap@school.in',
        'role' => SchoolRole::Teacher,
    ]))
        ->toThrow(ValidationException::class);

    // Q-6 + P-8: cooldown resend failure shows danger toast cleanly.
    config()->set('invitations.staff_daily_send_limit', 150);
    $longInvite->forceFill(['last_sent_at' => now()])->save();

    Livewire::test(StaffIndex::class)
        ->assertDontSee('(1/5)');

    Livewire::test(InvitationActionModal::class)
        ->call('resendInvitation', $longInvite->id)
        ->assertOk()
        ->assertDispatched('toast-show');

    // B-2: date picker receives Alpine reactive disabled bindings directly (not on an outer wrapper div).
    $modalHtml = Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $teacherMembership->id)
        ->html();

    expect($modalHtml)
        ->toContain('x-bind:data-disabled="(isLocked) ? \'true\' : \'false\'"')
        ->toContain('x-bind:disabled="Boolean(isLocked)"');

    // B-6: split-brain row (active profile + disabled membership) counts as Disabled in stats and filters.
    ['membership' => $splitBrain] = createStaffMember($school, SchoolRole::Teacher, staffProfileAttributes: ['staff_code' => 'STF-7777']);
    $splitBrain->disable();

    $stats = app(StaffDirectoryQuery::class)->stats($school->id);
    expect($stats['active_count'])->toBe(2)
        ->and($stats['disabled_count'])->toBe(1);

    $disabledFilter = app(StaffDirectoryQuery::class)->paginate($school->id, '', null, StaffStatusFilter::Disabled, 1, 25);
    $activeFilter = app(StaffDirectoryQuery::class)->paginate($school->id, '', null, StaffStatusFilter::Active, 1, 25);
    expect(array_column($disabledFilter->items(), 'key'))->toBe(['membership-'.$splitBrain->id])
        ->and(array_column($activeFilter->items(), 'key'))->not->toContain('membership-'.$splitBrain->id);

    // S-5: staff.view-only user can open the directory but gets 403 before 404 lookup on invitation actions.
    setPermissionsTeamId($school->id);
    $teacher->givePermissionTo(SchoolPermission::StaffView->value);
    actInSchoolForStaff($teacher, $school);
    Livewire::test(StaffIndex::class)->assertOk();
    Livewire::test(InvitationActionModal::class)
        ->call('resendInvitation', (string) Str::ulid())
        ->assertForbidden();

    // Q-4: localized label helper matches role value.
    expect(SchoolRole::Teacher->label())->toBe(__('Teacher'));
});

it('sorts the staff directory by name and joined date with sortable columns, interleaved invitations, and validated inputs', function () {
    $school = School::factory()->active()->create();

    ['user' => $owner, 'membership' => $ownerMembership] = createStaffMember(
        $school,
        SchoolRole::Owner,
        userAttributes: ['name' => 'Zoya Owner'],
        staffProfileAttributes: ['joined_at' => '2024-01-10'],
    );
    ['membership' => $midMembership] = createStaffMember(
        $school,
        SchoolRole::Teacher,
        userAttributes: ['name' => 'charlie teacher'],
        staffProfileAttributes: ['joined_at' => '2024-03-15'],
    );
    ['membership' => $alphaMembership] = createStaffMember(
        $school,
        SchoolRole::Accountant,
        userAttributes: ['name' => 'Alpha Accountant'],
        staffProfileAttributes: ['joined_at' => '2024-02-20'],
    );

    CurrentSchool::set($school);
    $inviteBeta = Invitation::factory()->for($school)->pending()->create([
        'name' => 'Beta Invite',
        'email' => 'beta.invite@school.in',
        'role' => SchoolRole::Teacher,
        'created_at' => now()->subMinutes(1),
    ]);
    $inviteDelta = Invitation::factory()->for($school)->pending()->create([
        'name' => 'Delta Invite',
        'email' => 'delta.invite@school.in',
        'role' => SchoolRole::Accountant,
        'created_at' => now()->subMinutes(2),
    ]);

    actInSchoolForStaff($owner, $school);

    $component = Livewire::test(StaffIndex::class)
        ->assertSet('sortBy', 'joined')
        ->assertSet('sortDirection', 'asc')
        ->assertSeeHtml('data-test="sort-staff-name"')
        ->assertSeeHtml('data-test="sort-staff-joined"');

    expect($component->html())
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-name")(?=[^>]*\baria-sort="none")[^>]*>/')
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-joined")(?=[^>]*\baria-sort="ascending")[^>]*>/');

    // Default joined asc: memberships oldest -> newest, followed by open invitations newest -> oldest.
    expect(array_column($component->get('staffs')->items(), 'key'))->toBe([
        'membership-'.$ownerMembership->id,
        'membership-'.$alphaMembership->id,
        'membership-'.$midMembership->id,
        'invitation-'.$inviteBeta->id,
        'invitation-'.$inviteDelta->id,
    ]);

    // Toggle joined desc: memberships newest -> oldest, invitations stay last newest -> oldest.
    $component->call('sort', 'joined')
        ->assertSet('sortBy', 'joined')
        ->assertSet('sortDirection', 'desc');

    expect($component->html())
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-name")(?=[^>]*\baria-sort="none")[^>]*>/')
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-joined")(?=[^>]*\baria-sort="descending")[^>]*>/');

    expect(array_column($component->get('staffs')->items(), 'key'))->toBe([
        'membership-'.$midMembership->id,
        'membership-'.$alphaMembership->id,
        'membership-'.$ownerMembership->id,
        'invitation-'.$inviteBeta->id,
        'invitation-'.$inviteDelta->id,
    ]);

    // Switch to name asc: memberships and invitations interleaved case-insensitively.
    $component->call('sort', 'name')
        ->assertSet('sortBy', 'name')
        ->assertSet('sortDirection', 'asc');

    expect($component->html())
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-name")(?=[^>]*\baria-sort="ascending")[^>]*>/')
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-joined")(?=[^>]*\baria-sort="none")[^>]*>/');

    expect(array_column($component->get('staffs')->items(), 'key'))->toBe([
        'membership-'.$alphaMembership->id,
        'invitation-'.$inviteBeta->id,
        'membership-'.$midMembership->id,
        'invitation-'.$inviteDelta->id,
        'membership-'.$ownerMembership->id,
    ]);

    // Toggle name desc: reversed interleaved order.
    $component->call('sort', 'name')
        ->assertSet('sortBy', 'name')
        ->assertSet('sortDirection', 'desc');

    expect($component->html())
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-name")(?=[^>]*\baria-sort="descending")[^>]*>/')
        ->toMatch('/<th\b(?=[^>]*\bdata-test="sort-staff-joined")(?=[^>]*\baria-sort="none")[^>]*>/');

    expect(array_column($component->get('staffs')->items(), 'key'))->toBe([
        'membership-'.$ownerMembership->id,
        'invitation-'.$inviteDelta->id,
        'membership-'.$midMembership->id,
        'invitation-'.$inviteBeta->id,
        'membership-'.$alphaMembership->id,
    ]);

    // Combined search + name sort works without joining users twice.
    $component->set('search', 'a')
        ->assertOk();
    expect(array_column($component->get('staffs')->items(), 'key'))->toBe([
        'membership-'.$ownerMembership->id,
        'invitation-'.$inviteDelta->id,
        'membership-'.$midMembership->id,
        'invitation-'.$inviteBeta->id,
        'membership-'.$alphaMembership->id,
    ]);
    $component->set('search', '');

    // Single-source filters sort cleanly without UNION ALL.
    $component->set('statusFilter', StaffStatusFilter::Active->value);
    expect(array_column($component->get('staffs')->items(), 'key'))->toBe([
        'membership-'.$ownerMembership->id,
        'membership-'.$midMembership->id,
        'membership-'.$alphaMembership->id,
    ]);

    $component->set('statusFilter', StaffStatusFilter::Pending->value);
    expect(array_column($component->get('staffs')->items(), 'key'))->toBe([
        'invitation-'.$inviteDelta->id,
        'invitation-'.$inviteBeta->id,
    ]);
    $component->set('statusFilter', '');

    // Tampered Livewire sort inputs are ignored/normalized safely.
    $component->call('sort', 'password')
        ->assertSet('sortBy', 'name')
        ->assertSet('sortDirection', 'desc')
        ->set('sortBy', 'email')
        ->assertSet('sortBy', 'joined')
        ->set('sortDirection', 'sideways')
        ->assertSet('sortDirection', 'asc');

    // Sorting resets pagination back to page 1.
    $component->set('paginators.page', 2)
        ->call('sort', 'name')
        ->assertSet('paginators.page', 1);

    // Query class rejects unsupported sort column/direction and paginates interleaved name sorts accurately.
    $query = app(StaffDirectoryQuery::class);

    expect(fn () => $query->paginate($school->id, '', null, null, 1, 25, sortBy: 'email'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $query->paginate($school->id, '', null, null, 1, 25, sortDirection: 'sideways'))
        ->toThrow(InvalidArgumentException::class);

    $page1 = $query->paginate($school->id, '', null, null, 1, 3, sortBy: StaffDirectoryQuery::SORT_NAME, sortDirection: 'asc');
    $page2 = $query->paginate($school->id, '', null, null, 2, 3, sortBy: StaffDirectoryQuery::SORT_NAME, sortDirection: 'asc');

    expect(array_column($page1->items(), 'key'))->toBe([
        'membership-'.$alphaMembership->id,
        'invitation-'.$inviteBeta->id,
        'membership-'.$midMembership->id,
    ])->and(array_column($page2->items(), 'key'))->toBe([
        'invitation-'.$inviteDelta->id,
        'membership-'.$ownerMembership->id,
    ]);
});

it('lets staff choose how many rows a directory page shows and ignores sizes it does not offer', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createStaffMember($school, SchoolRole::Owner, userAttributes: ['name' => 'Aa Owner']);

    $baseJoined = now()->subDays(40);
    for ($index = 1; $index <= 26; $index++) {
        $label = str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        ['membership' => $teacherMembership] = createStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => "Teacher {$label}"]);
        $teacherMembership->staffProfile->joined_at = $baseJoined->copy()->addMinutes($index);
        $teacherMembership->staffProfile->save();
    }

    actInSchoolForStaff($owner, $school);

    Livewire::test(StaffIndex::class)
        ->assertSeeHtml('data-test="perPage-select"')
        ->call('gotoPage', 2)
        ->set('perPage', '50')
        ->assertSet('perPage', 50)
        ->assertSet('paginators.page', 1)
        ->assertSee('Teacher 01')
        ->assertSee('Teacher 26')
        ->set('perPage', '-5')
        ->assertSet('perPage', 25)
        ->assertDontSee('Teacher 26');

    // The last offered size picked is remembered for this user's next visit.
    Livewire::test(StaffIndex::class)->assertSet('perPage', 50);

    expect($owner->fresh()?->table_page_sizes)->toBe(['staff' => 50]);

    $shared = Livewire::withQueryParams(['perPage' => '10'])
        ->test(StaffIndex::class)
        ->assertSet('perPage', 10);

    expect($shared->get('staffs')->count())->toBe(10);
});
