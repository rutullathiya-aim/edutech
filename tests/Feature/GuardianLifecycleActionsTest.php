<?php

use App\Actions\Guardians\UnlinkGuardianAccount;
use App\Actions\Staff\UpdateStaff;
use App\Actions\Students\DetachGuardian;
use App\Actions\Students\UpdateGuardian;
use App\Enums\GuardianRelationship;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Models\Activity;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
});

/**
 * Provision an active member with a role in the given school.
 *
 * @return array{user: User, membership: Membership}
 */
function createGuardianLifecycleMember(School $school, SchoolRole $role, array $userOverrides = []): array
{
    $user = User::factory()->create($userOverrides);

    $membership = Membership::factory()
        ->active()
        ->for($user)
        ->for($school)
        ->create([
            'status' => MembershipStatus::Active,
        ]);

    if ($role->isStaff()) {
        StaffProfile::factory()->active()->for($school)->for($membership)->create();
    }

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    $user->assignRole($role->value);
    $user->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    return ['user' => $user, 'membership' => $membership];
}

/**
 * Create a student with a primary guardian and an optional secondary guardian in the school.
 *
 * @return array{student: Student, primary: Guardian, secondary: Guardian|null}
 */
function createStudentWithGuardians(School $school, bool $withSecondary = false): array
{
    $student = Student::factory()->for($school)->create();
    $primary = Guardian::factory()->for($school)->create([
        'name' => 'Ramesh Patel',
        'mobile' => '9876543210',
        'email' => 'ramesh@example.com',
        'occupation' => 'Farmer',
    ]);

    StudentGuardian::factory()
        ->for($school)
        ->for($student)
        ->for($primary)
        ->primary()
        ->create(['relationship' => GuardianRelationship::Father]);

    $secondary = null;

    if ($withSecondary) {
        $secondary = Guardian::factory()->for($school)->create([
            'name' => 'Meena Patel',
            'mobile' => '9876543211',
            'email' => 'meena@example.com',
            'occupation' => 'Teacher',
        ]);

        StudentGuardian::factory()
            ->for($school)
            ->for($student)
            ->for($secondary)
            ->create([
                'relationship' => GuardianRelationship::Mother,
                'is_primary' => false,
            ]);
    }

    return compact('student', 'primary', 'secondary');
}

test('UpdateGuardian updates directory fields, normalizes contacts, preserves pending invite when contacts stay equivalent, and leaves linked user contacts untouched', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createGuardianLifecycleMember($school, SchoolRole::Owner);
    ['user' => $parentUser] = createGuardianLifecycleMember($school, SchoolRole::Parent, [
        'email' => 'parent.login@example.com',
        'mobile' => '+919999888877',
    ]);

    CurrentSchool::set($school);

    $guardian = Guardian::factory()->for($school)->create([
        'user_id' => $parentUser->id,
        'name' => 'Old Name',
        'mobile' => '+919876543210',
        'email' => 'old.dir@example.com',
        'occupation' => 'Shopkeeper',
    ]);

    $student = Student::factory()->for($school)->create();
    StudentGuardian::factory()->for($school)->for($student)->for($guardian)->primary()->create();

    // Create an unlinked guardian with an open pending invitation to verify non-contact edits do not revoke it.
    $invitedGuardian = Guardian::factory()->for($school)->create([
        'name' => 'Anita Verma',
        'mobile' => '+919123456780',
        'email' => 'anita@example.com',
        'occupation' => 'Accountant',
    ]);
    StudentGuardian::factory()->for($school)->for($student)->for($invitedGuardian)->create([
        'relationship' => GuardianRelationship::Mother,
        'is_primary' => false,
    ]);
    [$pendingInvite] = Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $invitedGuardian->id,
        'name' => $invitedGuardian->name,
        'mobile' => $invitedGuardian->mobile,
        'email' => $invitedGuardian->email,
        'role' => SchoolRole::Parent,
    ]);

    $action = app(UpdateGuardian::class);

    // Updating name and occupation (with equivalent mobile/email formatting) keeps pending invitation intact.
    $nonContactResult = $action->handle($owner, $invitedGuardian, [
        'expected_version' => $invitedGuardian->versionToken(),
        'name' => '  Anita S. Verma  ',
        'mobile' => '091234 56780',
        'email' => '  ANITA@EXAMPLE.COM  ',
        'occupation' => '   ',
    ]);

    expect($nonContactResult['revoked_pending_invitation'])->toBeFalse()
        ->and($nonContactResult['guardian']->name)->toBe('Anita S. Verma')
        ->and($nonContactResult['guardian']->mobile)->toBe('+919123456780')
        ->and($nonContactResult['guardian']->email)->toBe('anita@example.com')
        ->and($nonContactResult['guardian']->occupation)->toBeNull()
        ->and($pendingInvite->fresh()?->isPending())->toBeTrue();

    // Updating directory mobile & email on linked guardian updates guardian only, leaving User login contacts untouched.
    $linkedResult = $action->handle($owner, $guardian, [
        'expected_version' => $guardian->versionToken(),
        'name' => 'Ramesh K. Patel',
        'mobile' => '98765 43299',
        'email' => 'NEW.DIR@EXAMPLE.COM',
        'occupation' => 'Engineer',
    ]);

    $freshUser = $parentUser->fresh();

    expect($linkedResult['revoked_pending_invitation'])->toBeFalse()
        ->and($linkedResult['guardian']->name)->toBe('Ramesh K. Patel')
        ->and($linkedResult['guardian']->mobile)->toBe('+919876543299')
        ->and($linkedResult['guardian']->email)->toBe('new.dir@example.com')
        ->and($linkedResult['guardian']->occupation)->toBe('Engineer')
        ->and($linkedResult['guardian']->user_id)->toBe($parentUser->id)
        ->and($freshUser?->email)->toBe('parent.login@example.com')
        ->and($freshUser?->mobile)->toBe('+919999888877');
});

test('UpdateGuardian revokes open invitations in current school when mobile or email changes without affecting other schools', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $ownerA] = createGuardianLifecycleMember($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $guardianB = Guardian::factory()->for($schoolB)->create([
        'mobile' => '+919876543210',
        'email' => 'shared@example.com',
    ]);
    [$inviteB] = Invitation::createWithToken([
        'school_id' => $schoolB->id,
        'guardian_id' => $guardianB->id,
        'name' => $guardianB->name,
        'mobile' => $guardianB->mobile,
        'email' => $guardianB->email,
        'role' => SchoolRole::Parent,
    ]);

    CurrentSchool::set($schoolA);
    ['primary' => $father, 'secondary' => $mother] = createStudentWithGuardians($schoolA, withSecondary: true);

    [$fatherInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $father->id,
        'name' => $father->name,
        'mobile' => $father->mobile,
        'email' => $father->email,
        'role' => SchoolRole::Parent,
    ]);

    [$motherInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $mother->id,
        'name' => $mother->name,
        'mobile' => $mother->mobile,
        'email' => $mother->email,
        'role' => SchoolRole::Parent,
    ]);

    $action = app(UpdateGuardian::class);

    // Changing mobile revokes open invitation.
    $mobileChangedResult = $action->handle($ownerA, $father, [
        'expected_version' => $father->versionToken(),
        'name' => $father->name,
        'mobile' => '9876543298',
        'email' => $father->email,
        'occupation' => $father->occupation,
    ]);

    expect($mobileChangedResult['revoked_pending_invitation'])->toBeTrue()
        ->and($fatherInvite->fresh()?->isRevoked())->toBeTrue()
        ->and($fatherInvite->fresh()?->open_flag)->toBeNull();

    // Changing email (while keeping mobile identical) also revokes open invitation.
    $emailChangedResult = $action->handle($ownerA, $mother, [
        'expected_version' => $mother->versionToken(),
        'name' => $mother->name,
        'mobile' => $mother->mobile,
        'email' => 'meena.new@example.com',
        'occupation' => $mother->occupation,
    ]);

    expect($emailChangedResult['revoked_pending_invitation'])->toBeTrue()
        ->and($motherInvite->fresh()?->isRevoked())->toBeTrue()
        ->and($motherInvite->fresh()?->open_flag)->toBeNull()
        ->and($inviteB->fresh()?->isPending())->toBeTrue()
        ->and($inviteB->fresh()?->open_flag)->toBe(1);
});

test('UpdateGuardian requires mobile when guardian is primary on any linked student and allows null mobile when non-primary everywhere', function () {
    $school = School::factory()->active()->create();
    ['user' => $admin] = createGuardianLifecycleMember($school, SchoolRole::Admin);

    CurrentSchool::set($school);
    ['student' => $student1, 'primary' => $father, 'secondary' => $mother] = createStudentWithGuardians($school, withSecondary: true);

    // Make mother primary on a sibling student, while remaining non-primary on student1.
    $student2 = Student::factory()->for($school)->create();
    StudentGuardian::factory()->for($school)->for($student2)->for($mother)->primary()->create([
        'relationship' => GuardianRelationship::Mother,
    ]);
    StudentGuardian::factory()->for($school)->for($student2)->for($father)->create([
        'relationship' => GuardianRelationship::Father,
        'is_primary' => false,
    ]);

    $action = app(UpdateGuardian::class);

    // Primary on student1: clearing mobile fails.
    expect(fn () => $action->handle($admin, $father, [
        'expected_version' => $father->versionToken(),
        'name' => $father->name,
        'mobile' => '',
        'email' => $father->email,
    ]))->toThrow(ValidationException::class);

    // Non-primary on student1, but primary on sibling student2: clearing mobile still fails.
    expect(fn () => $action->handle($admin, $mother, [
        'expected_version' => $mother->versionToken(),
        'name' => $mother->name,
        'mobile' => null,
        'email' => $mother->email,
    ]))->toThrow(ValidationException::class);

    // Invalid Indian mobile format rejected.
    expect(fn () => $action->handle($admin, $father, [
        'expected_version' => $father->versionToken(),
        'name' => $father->name,
        'mobile' => '1234567890',
    ]))->toThrow(ValidationException::class);

    // Detach mother from student2 so mother is non-primary everywhere in the school; clearing mobile now succeeds.
    StudentGuardian::query()->where('student_id', $student2->id)->where('guardian_id', $mother->id)->delete();

    $updatedMother = $action->handle($admin, $mother, [
        'expected_version' => $mother->versionToken(),
        'name' => $mother->name,
        'mobile' => '',
        'email' => 'meena@example.com',
        'occupation' => 'Artist',
    ]);

    expect($updatedMother['guardian']->mobile)->toBeNull()
        ->and($updatedMother['guardian']->occupation)->toBe('Artist');
});

test('UpdateGuardian and UnlinkGuardianAccount enforce school isolation and StudentsManage authorization', function (SchoolRole $unauthorizedRole) {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $actor] = createGuardianLifecycleMember($schoolA, $unauthorizedRole);
    ['user' => $ownerA] = createGuardianLifecycleMember($schoolA, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    ['primary' => $foreignGuardian] = createStudentWithGuardians($schoolB);

    CurrentSchool::set($schoolA);
    ['primary' => $guardianA] = createStudentWithGuardians($schoolA);

    // Unauthorized roles in School A receive 403.
    expect(fn () => app(UpdateGuardian::class)->handle($actor, $guardianA, [
        'expected_version' => $guardianA->versionToken(),
        'name' => 'Blocked Edit',
        'mobile' => '9876543210',
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => app(UnlinkGuardianAccount::class)->handle($actor, $guardianA))
        ->toThrow(AuthorizationException::class);

    // Cross-school guardian rejected with 404 even for Owner.
    expect(fn () => app(UpdateGuardian::class)->handle($ownerA, $foreignGuardian, [
        'expected_version' => $foreignGuardian->versionToken(),
        'name' => 'Cross School',
        'mobile' => '9876543210',
    ]))->toThrow(ModelNotFoundException::class);

    expect(fn () => app(UnlinkGuardianAccount::class)->handle($ownerA, $foreignGuardian))
        ->toThrow(ModelNotFoundException::class);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
    'Parent' => [SchoolRole::Parent],
    'Student' => [SchoolRole::Student],
]);

test('UnlinkGuardianAccount clears user_id, revokes open invitation, removes Parent role, disables parent-only membership, preserves staff/other-school memberships, and restores team context', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $ownerA] = createGuardianLifecycleMember($schoolA, SchoolRole::Owner);

    // 1. Parent-only user linked across BOTH School A and School B.
    $parentUser = User::factory()->create([
        'email' => 'shared.parent@example.com',
        'mobile' => '+919876500001',
    ]);
    $membershipA = Membership::factory()->active()->for($parentUser)->for($schoolA)->create();
    $membershipB = Membership::factory()->active()->for($parentUser)->for($schoolB)->create();
    setPermissionsTeamId($schoolA->id);
    $parentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId($schoolB->id);
    $parentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    CurrentSchool::set($schoolB);
    $guardianB = Guardian::factory()->for($schoolB)->create(['user_id' => $parentUser->id]);
    [$inviteB] = Invitation::createWithToken([
        'school_id' => $schoolB->id,
        'guardian_id' => $guardianB->id,
        'name' => $guardianB->name,
        'mobile' => $guardianB->mobile,
        'role' => SchoolRole::Parent,
    ]);

    CurrentSchool::set($schoolA);
    $guardianA = Guardian::factory()->for($schoolA)->create(['user_id' => $parentUser->id]);
    [$inviteA] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $guardianA->id,
        'name' => $guardianA->name,
        'mobile' => $guardianA->mobile,
        'role' => SchoolRole::Parent,
    ]);

    // Caller currently has a different permissions team ID set; UnlinkGuardianAccount must restore it cleanly.
    setPermissionsTeamId($schoolB->id);

    $resultMembership = app(UnlinkGuardianAccount::class)->handle($ownerA, $guardianA);

    expect(getPermissionsTeamId())->toBe($schoolB->id)
        ->and($guardianA->fresh()?->user_id)->toBeNull()
        ->and($inviteA->fresh()?->isRevoked())->toBeTrue()
        ->and($resultMembership)->not->toBeNull()
        ->and($resultMembership?->id)->toBe($membershipA->id)
        ->and($resultMembership?->isDisabled())->toBeTrue()
        ->and($parentUser->fresh()?->rolesForSchool($schoolA->id))->toBe([])
        ->and($parentUser->fresh()?->email)->toBe('shared.parent@example.com')
        ->and($parentUser->fresh()?->mobile)->toBe('+919876500001')
        // School B must be completely untouched.
        ->and($guardianB->fresh()?->user_id)->toBe($parentUser->id)
        ->and($inviteB->fresh()?->isPending())->toBeTrue()
        ->and($membershipB->fresh()?->isActive())->toBeTrue()
        ->and($parentUser->fresh()?->rolesForSchool($schoolB->id))->toBe([SchoolRole::Parent]);

    // 2. Dual-role Teacher + Parent user in School A: unlinking keeps Membership Active and Teacher role intact.
    ['user' => $teacherParent, 'membership' => $teacherMembership] = createGuardianLifecycleMember($schoolA, SchoolRole::Teacher);
    setPermissionsTeamId($schoolA->id);
    $teacherParent->assignRole(SchoolRole::Parent->value);
    $teacherGuardian = Guardian::factory()->for($schoolA)->create(['user_id' => $teacherParent->id]);

    $teacherResult = app(UnlinkGuardianAccount::class)->handle($ownerA, $teacherGuardian);

    expect($teacherGuardian->fresh()?->user_id)->toBeNull()
        ->and($teacherResult?->id)->toBe($teacherMembership->id)
        ->and($teacherResult?->isActive())->toBeTrue()
        ->and($teacherParent->fresh()?->rolesForSchool($schoolA->id))->toBe([SchoolRole::Teacher]);

    // 3. Guardian with no user_id and only an open invitation: revokes invitation and returns null cleanly.
    $inviteOnlyGuardian = Guardian::factory()->for($schoolA)->create(['user_id' => null]);
    [$pendingOnly] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $inviteOnlyGuardian->id,
        'name' => $inviteOnlyGuardian->name,
        'mobile' => $inviteOnlyGuardian->mobile,
        'role' => SchoolRole::Parent,
    ]);

    $nullResult = app(UnlinkGuardianAccount::class)->handle($ownerA, $inviteOnlyGuardian);

    expect($nullResult)->toBeNull()
        ->and($pendingOnly->fresh()?->isRevoked())->toBeTrue();

    // Verify audit activity entry was recorded without leaking sensitive fields.
    $audit = Activity::where('event', 'guardian_account_unlinked')
        ->where('subject_id', $guardianA->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->school_id)->toBe($schoolA->id);
});

test('DetachGuardian keeps portal account linked while guardian still has a sibling in school and unlinks when detaching the final student', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $ownerA] = createGuardianLifecycleMember($schoolA, SchoolRole::Owner);
    ['user' => $parentUser, 'membership' => $parentMembershipA] = createGuardianLifecycleMember($schoolA, SchoolRole::Parent);

    // Also link parentUser in School B to verify tenant isolation on detach cleanup.
    $membershipB = Membership::factory()->active()->for($parentUser)->for($schoolB)->create();
    setPermissionsTeamId($schoolB->id);
    $parentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    CurrentSchool::set($schoolB);
    $guardianB = Guardian::factory()->for($schoolB)->create(['user_id' => $parentUser->id]);
    $studentB = Student::factory()->for($schoolB)->create();
    StudentGuardian::factory()->for($schoolB)->for($studentB)->for($guardianB)->primary()->create();

    CurrentSchool::set($schoolA);
    $student1 = Student::factory()->for($schoolA)->create();
    $student2 = Student::factory()->for($schoolA)->create();

    $father = Guardian::factory()->for($schoolA)->create([
        'user_id' => $parentUser->id,
        'name' => 'Ramesh Patel',
        'mobile' => '9876543210',
    ]);
    $mother = Guardian::factory()->for($schoolA)->create([
        'user_id' => null,
        'name' => 'Meena Patel',
        'mobile' => '9876543211',
    ]);

    // Student 1 has Father (primary) + Mother (secondary); Student 2 also has Father (primary) + Mother (secondary).
    StudentGuardian::factory()->for($schoolA)->for($student1)->for($father)->primary()->create();
    StudentGuardian::factory()->for($schoolA)->for($student1)->for($mother)->create([
        'relationship' => GuardianRelationship::Mother,
        'is_primary' => false,
    ]);
    StudentGuardian::factory()->for($schoolA)->for($student2)->for($father)->primary()->create();
    StudentGuardian::factory()->for($schoolA)->for($student2)->for($mother)->create([
        'relationship' => GuardianRelationship::Mother,
        'is_primary' => false,
    ]);

    [$motherInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $mother->id,
        'name' => $mother->name,
        'mobile' => $mother->mobile,
        'role' => SchoolRole::Parent,
    ]);

    $detachAction = app(DetachGuardian::class);

    // 1. Detach Father from Student 1 (while Student 2 still links Father): portal account MUST stay linked.
    $detachAction->handle($ownerA, $student1, $father, $mother);

    expect($father->fresh()?->user_id)->toBe($parentUser->id)
        ->and($parentMembershipA->fresh()?->isActive())->toBeTrue()
        ->and($parentUser->fresh()?->rolesForSchool($schoolA->id))->toBe([SchoolRole::Parent]);

    // 2. Detach Father from Student 2 (his final student in School A): portal account MUST unlink & disable School A membership.
    $detachAction->handle($ownerA, $student2, $father, $mother);

    expect($father->fresh()?->user_id)->toBeNull()
        ->and($parentMembershipA->fresh()?->isDisabled())->toBeTrue()
        ->and($parentUser->fresh()?->rolesForSchool($schoolA->id))->toBe([])
        // School B stays untouched.
        ->and($guardianB->fresh()?->user_id)->toBe($parentUser->id)
        ->and($membershipB->fresh()?->isActive())->toBeTrue()
        ->and($parentUser->fresh()?->rolesForSchool($schoolB->id))->toBe([SchoolRole::Parent]);

    // 3. Detach Mother from Student 1 (while Student 2 still links Mother): pending invitation MUST remain pending.
    $aunt = Guardian::factory()->for($schoolA)->create(['mobile' => '9876543212']);
    StudentGuardian::factory()->for($schoolA)->for($student1)->for($aunt)->create([
        'relationship' => GuardianRelationship::Other,
        'is_primary' => false,
    ]);

    $detachAction->handle($ownerA, $student1, $mother, $aunt);
    expect($motherInvite->fresh()?->isPending())->toBeTrue();

    // Re-attach Father to Student 2 as secondary so Mother can be detached from Student 2 (her final student).
    StudentGuardian::factory()->for($schoolA)->for($student2)->for($father)->create([
        'relationship' => GuardianRelationship::Father,
        'is_primary' => false,
    ]);

    // 4. Detach Mother from Student 2 (her final student in School A): open invitation MUST be revoked automatically.
    $detachAction->handle($ownerA, $student2, $mother, $father);

    expect($motherInvite->fresh()?->isRevoked())->toBeTrue()
        ->and($motherInvite->fresh()?->open_flag)->toBeNull();
});

test('UnlinkGuardianAccount disables membership when unlinking a disabled dual-role Teacher and Parent while preserving disabled staff profile', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = createGuardianLifecycleMember($school, SchoolRole::Owner);
    ['user' => $dualUser, 'membership' => $dualMembership] = createGuardianLifecycleMember($school, SchoolRole::Teacher);

    $dualProfile = $dualMembership->staffProfile()->firstOrFail();
    $dualProfile->staff_code = 'STF-0088';
    $dualProfile->save();

    setPermissionsTeamId($school->id);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');
    $dualUser->assignRole(SchoolRole::Parent->value);
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');

    CurrentSchool::set($school);

    $guardian = Guardian::factory()->for($school)->create(['user_id' => $dualUser->id]);

    app(UpdateStaff::class)->handle($owner, $dualMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $dualProfile->versionToken($dualUser, $dualMembership),
    ]);

    $dualMembership->refresh();
    $dualProfile->refresh();

    expect($dualMembership->isActive())->toBeTrue()
        ->and($dualProfile->isDisabled())->toBeTrue()
        ->and($dualProfile->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($dualUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent]);

    $unlinkedMembership = app(UnlinkGuardianAccount::class)->handle($owner, $guardian);

    $dualProfile->refresh();

    expect($guardian->fresh()?->user_id)->toBeNull()
        ->and($unlinkedMembership?->id)->toBe($dualMembership->id)
        ->and($unlinkedMembership?->isDisabled())->toBeTrue()
        ->and($dualUser->fresh()?->rolesForSchool($school->id))->toBe([])
        ->and($dualProfile->isDisabled())->toBeTrue()
        ->and($dualProfile->staff_code)->toBe('STF-0088')
        ->and($dualProfile->disabled_roles)->toBe([SchoolRole::Teacher->value]);
});
