<?php

use App\Enums\GuardianRelationship;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Livewire\Students\Show\Guardians as StudentsShowGuardians;
use App\Livewire\Students\Show\Index as StudentsShow;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Notifications\ParentInvitationNotification;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    test()->seed(PermissionSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
    CarbonImmutable::setTestNow();
});

/**
 * Provision a member with a role inside the given school.
 *
 * @param  array<string, mixed>  $userOverrides
 */
function createGuardianUiMember(
    School $school,
    SchoolRole $role,
    array $userOverrides = [],
    MembershipStatus $status = MembershipStatus::Active,
): User {
    $user = User::factory()->create($userOverrides);

    $membership = Membership::factory()
        ->for($user)
        ->for($school)
        ->create([
            'status' => $status,
            'disabled_at' => $status === MembershipStatus::Disabled ? now() : null,
        ]);

    if ($role->isStaff()) {
        $profileFactory = $status === MembershipStatus::Disabled
            ? StaffProfile::factory()->disabled([$role->value])
            : StaffProfile::factory()->active();

        $profileFactory->for($school)->for($membership)->create();
    }

    if ($status === MembershipStatus::Active || ! $role->isStaff()) {
        setPermissionsTeamId($school->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $user->assignRole($role->value);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        setPermissionsTeamId(null);
    }

    return $user;
}

/**
 * Seed a school class, section, and student with a primary guardian in the school.
 *
 * @param  array<string, mixed>  $guardianOverrides
 * @return array{year: AcademicYear, schoolClass: SchoolClass, section: Section, student: Student, guardian: Guardian}
 */
function createGuardianUiStudent(School $school, array $guardianOverrides = []): array
{
    CurrentSchool::set($school);

    $year = AcademicYear::factory()->for($school)->current()->create([
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 4']);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    $student = Student::factory()->for($school)->create();
    $guardian = Guardian::factory()->for($school)->create([
        'name' => 'Ramesh Patel',
        'mobile' => '9876543210',
        'email' => null,
        'occupation' => 'Farmer',
        ...$guardianOverrides,
    ]);

    StudentGuardian::factory()
        ->for($school)
        ->for($student)
        ->for($guardian)
        ->primary()
        ->create(['relationship' => GuardianRelationship::Father]);

    Enrollment::factory()->for($school)->for($student)->forSection($section)->create([
        'enrolled_on' => '2026-04-01',
    ]);

    CurrentSchool::forget();

    return compact('year', 'schoolClass', 'section', 'student', 'guardian');
}

test('teacher sees portal status badges only without action buttons and receives 403 on all mutating methods', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $teacher = createGuardianUiMember($school, SchoolRole::Teacher);
    $accountant = createGuardianUiMember($school, SchoolRole::Accountant);

    $seeded = createGuardianUiStudent($school, [
        'name' => 'Connected Father',
        'email' => 'dir.connected@example.com',
        'mobile' => '9876543210',
    ]);

    $connectedUser = createGuardianUiMember($school, SchoolRole::Parent, [
        'email' => 'secret.login.parent@example.com',
        'mobile' => '+919988776655',
    ]);
    $seeded['guardian']->forceFill(['user_id' => $connectedUser->id])->save();

    CurrentSchool::set($school);

    $pendingEmailGuardian = Guardian::factory()->for($school)->create([
        'name' => 'Pending Mother',
        'email' => 'pending.mother@example.com',
        'mobile' => '9876543211',
    ]);
    StudentGuardian::factory()->for($school)->for($seeded['student'])->for($pendingEmailGuardian)->create([
        'relationship' => GuardianRelationship::Mother,
        'is_primary' => false,
    ]);
    [$pendingEmailInvite] = Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $pendingEmailGuardian->id,
        'name' => $pendingEmailGuardian->name,
        'email' => $pendingEmailGuardian->email,
        'mobile' => $pendingEmailGuardian->mobile,
        'role' => SchoolRole::Parent,
    ]);

    $notEnabledGuardian = Guardian::factory()->for($school)->create([
        'name' => 'Uninvited Uncle',
        'email' => null,
        'mobile' => '9876543212',
    ]);
    StudentGuardian::factory()->for($school)->for($seeded['student'])->for($notEnabledGuardian)->create([
        'relationship' => GuardianRelationship::Guardian,
        'is_primary' => false,
    ]);

    CurrentSchool::forget();

    foreach ([$teacher, $accountant] as $viewer) {
        $html = (string) $this->actingAs($viewer)
            ->get(route('students.show', [
                'school' => $school->id,
                'student' => $seeded['student']->id,
                'tab' => 'guardians',
            ]))
            ->assertOk()
            ->getContent();

        expect($html)
            ->toContain('Connected')
            ->toContain('Invite pending')
            ->toContain('Not enabled')
            ->toContain('se***@example.com')
            ->not->toContain('secret.login.parent@example.com')
            ->not->toContain('9988776655')
            ->not->toContain("data-test=\"enable-portal-{$notEnabledGuardian->id}\"")
            ->not->toContain("data-test=\"resend-portal-invite-{$pendingEmailGuardian->id}\"")
            ->not->toContain("data-test=\"revoke-portal-invite-{$pendingEmailGuardian->id}\"")
            ->not->toContain("data-test=\"unlink-portal-{$seeded['guardian']->id}\"")
            ->not->toContain("data-test=\"edit-guardian-{$seeded['guardian']->id}\"")
            ->not->toContain('data-test="edit-guardian-modal"')
            ->not->toContain('data-test="unlink-guardian-portal-modal"')
            ->not->toContain('data-test="guardian-activation-link-modal"');
    }

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $teacherComponent = Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']]);

    $teacherComponent->set('showEditGuardianModal', true)->assertSet('showEditGuardianModal', false);
    $teacherComponent->set('showUnlinkPortalModal', true)->assertSet('showUnlinkPortalModal', false);
    $teacherComponent->set('showActivationLinkModal', true)->assertSet('showActivationLinkModal', false);

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('sendPortalInvite', $notEnabledGuardian->id)
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('resendPortalInvite', $pendingEmailInvite->id)
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('regenerateActivationLink', $notEnabledGuardian->id)
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('revokePortalInvite', $pendingEmailInvite->id)
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('openUnlinkPortalModal', $seeded['guardian']->id)
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('unlinkPortalAccount')
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('unlinkPortalAccount', $seeded['guardian']->id)
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('openEditGuardianModal', $seeded['guardian']->id)
        ->assertForbidden();

    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('saveEditedGuardian')
        ->assertForbidden();

    // Even malformed ID probes return 403 rather than 404 oracle for Teacher.
    Livewire::actingAs($teacher)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->call('sendPortalInvite', 'not-a-ulid')
        ->assertForbidden();

    expect($pendingEmailInvite->fresh()?->isPending())->toBeTrue()
        ->and($seeded['guardian']->fresh()?->user_id)->toBe($connectedUser->id);
    Notification::assertNothingSent();

    // Parent and Student are forbidden from even viewing/mounting Guardians; Disabled Admin gets 404 on route and 403 on mount.
    foreach ([
        createGuardianUiMember($school, SchoolRole::Parent),
        createGuardianUiMember($school, SchoolRole::Student),
    ] as $forbiddenViewer) {
        Livewire::actingAs($forbiddenViewer)
            ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
            ->assertForbidden();
    }

    $disabledAdmin = createGuardianUiMember($school, SchoolRole::Admin, [], MembershipStatus::Disabled);
    $this->actingAs($disabledAdmin)
        ->get(route('students.show', [
            'school' => $school->id,
            'student' => $seeded['student']->id,
            'tab' => 'guardians',
        ]))
        ->assertNotFound();

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    Livewire::actingAs($disabledAdmin)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->assertForbidden();
});

test('owner sees expired invite badge, resends expired email invite, and does not see reset password link for email-login connected guardians', function () {
    Notification::fake();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17 12:00:00', 'Asia/Kolkata'));

    $school = School::factory()->active()->create();
    $owner = createGuardianUiMember($school, SchoolRole::Owner);
    $seeded = createGuardianUiStudent($school, [
        'name' => 'Connected Email Father',
        'email' => 'father.dir@example.com',
        'mobile' => '9876543210',
    ]);

    $emailParentUser = createGuardianUiMember($school, SchoolRole::Parent, [
        'email' => 'private.email.login@example.com',
        'mobile' => '+919876500099',
    ]);
    $seeded['guardian']->forceFill(['user_id' => $emailParentUser->id])->save();

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $expiredEmailGuardian = Guardian::factory()->for($school)->create([
        'name' => 'Expired Mother',
        'email' => 'expired.mother@example.com',
        'mobile' => '9876543211',
    ]);
    StudentGuardian::factory()->for($school)->for($seeded['student'])->for($expiredEmailGuardian)->create([
        'relationship' => GuardianRelationship::Mother,
        'is_primary' => false,
    ]);
    [$expiredInvite] = Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $expiredEmailGuardian->id,
        'name' => $expiredEmailGuardian->name,
        'email' => $expiredEmailGuardian->email,
        'mobile' => $expiredEmailGuardian->mobile,
        'role' => SchoolRole::Parent,
        'expires_at' => now()->subHour(),
        'last_sent_at' => now()->subDays(8),
    ]);

    $component = Livewire::actingAs($owner)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->assertSee('Connected')
        ->assertSee('pr***@example.com')
        ->assertDontSee('private.email.login@example.com')
        ->assertDontSee('9876500099')
        ->assertDontSee("data-test=\"reset-password-link-{$seeded['guardian']->id}\"", false)
        ->assertSee("data-test=\"unlink-portal-{$seeded['guardian']->id}\"", false)
        ->assertSee('Uses email login')
        ->assertSee('Invite expired')
        ->assertSee("data-test=\"resend-portal-invite-{$expiredEmailGuardian->id}\"", false);

    // Resending an expired email invite restores pending status and sends notification.
    $component->call('resendPortalInvite', $expiredInvite->id)
        ->assertHasNoErrors()
        ->assertSee('Invite pending');

    expect($expiredInvite->fresh()?->isPending())->toBeTrue();

    Notification::assertSentOnDemand(ParentInvitationNotification::class);
});

test('admin and owner send email invite, enforce resend cooldown, resend after cooldown, and revoke cleanly', function () {
    Notification::fake();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17 10:00:00', 'Asia/Kolkata'));

    $school = School::factory()->active()->create();
    $admin = createGuardianUiMember($school, SchoolRole::Admin);
    $seeded = createGuardianUiStudent($school, [
        'name' => 'Meera Joshi',
        'email' => 'meera.joshi@example.com',
        'mobile' => '9876543210',
    ]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $contactlessGuardian = Guardian::factory()->for($school)->create([
        'name' => 'No Contact Guardian',
        'email' => null,
        'mobile' => null,
    ]);
    StudentGuardian::factory()->for($school)->for($seeded['student'])->for($contactlessGuardian)->create([
        'relationship' => GuardianRelationship::Other,
        'is_primary' => false,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->assertSee("data-test=\"enable-portal-{$seeded['guardian']->id}\"", false)
        ->assertSee('Add an email address or mobile number to enable portal access.');

    // Contactless guardian fails server-side with ValidationException if invoked directly.
    $component->call('sendPortalInvite', $contactlessGuardian->id)
        ->assertHasErrors(['guardian'])
        ->assertSee('data-test="portal-action-error"', false);

    // Send email invitation.
    $component->call('sendPortalInvite', $seeded['guardian']->id)
        ->assertHasNoErrors()
        ->assertSet('showActivationLinkModal', false)
        ->assertSet('generatedActivationUrl', null)
        ->assertSee('Invite pending')
        ->assertSee('me***@example.com')
        ->assertSee("data-test=\"resend-portal-invite-{$seeded['guardian']->id}\"", false)
        ->assertSee("data-test=\"revoke-portal-invite-{$seeded['guardian']->id}\"", false);

    $invitation = Invitation::query()
        ->where('school_id', $school->id)
        ->where('guardian_id', $seeded['guardian']->id)
        ->open()
        ->firstOrFail();

    expect($invitation->email)->toBe('meera.joshi@example.com');

    Notification::assertSentOnDemand(
        ParentInvitationNotification::class,
        fn (ParentInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $channels === ['mail']
            && ($notifiable->routes['mail'] ?? null) === 'meera.joshi@example.com',
    );

    // Resend within cooldown rejects cleanly with visible error.
    CarbonImmutable::setTestNow(now()->addSeconds(20));
    $component->call('resendPortalInvite', $invitation->id)
        ->assertHasErrors(['invitation'])
        ->assertSee('data-test="portal-action-error"', false);

    // Resend after cooldown succeeds.
    CarbonImmutable::setTestNow(now()->addSeconds(61));
    $component->call('resendPortalInvite', $invitation->id)
        ->assertHasNoErrors();

    // Revoke returns card to Not enabled.
    $component->call('revokePortalInvite', $invitation->id)
        ->assertHasNoErrors()
        ->assertSee('Not enabled')
        ->assertSee("data-test=\"enable-portal-{$seeded['guardian']->id}\"", false);

    expect($invitation->fresh()?->isRevoked())->toBeTrue();
});

test('owner generates mobile-only one-time activation link, hides it on refresh, regenerates, issues recovery link, and unlinks', function () {
    Notification::fake();

    $schoolA = School::factory()->active()->create(['name' => 'Vidya School']);
    $schoolB = School::factory()->active()->create(['name' => 'Other School']);
    $owner = createGuardianUiMember($schoolA, SchoolRole::Owner);
    $seeded = createGuardianUiStudent($schoolA, [
        'name' => 'Ramesh Patel',
        'email' => null,
        'mobile' => '9876543210',
    ]);

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    $component = Livewire::actingAs($owner)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']]);

    // 1. Generate initial mobile activation link -> shown in modal with copy & WhatsApp helpers.
    $component->call('sendPortalInvite', $seeded['guardian']->id)
        ->assertHasNoErrors()
        ->assertSet('showActivationLinkModal', true)
        ->assertSee('data-test="guardian-activation-link-modal"', false)
        ->assertSee('data-test="copy-activation-link-button"', false)
        ->assertSee('data-test="copy-whatsapp-message-button"', false);

    $firstUrl = $component->get('generatedActivationUrl');
    expect($firstUrl)->toBeString()->toContain('/invitations/');
    $firstRawToken = basename((string) parse_url((string) $firstUrl, PHP_URL_PATH));

    Notification::assertNothingSent();
    $component->assertSee($firstUrl);

    // Closing modal wipes transient activation URL.
    $component->call('resetActivationLinkModal')
        ->assertSet('showActivationLinkModal', false)
        ->assertSet('generatedActivationUrl', null)
        ->assertDontSee($firstUrl);

    // Fresh page load / refresh NEVER re-shows raw URL.
    $refreshedHtml = (string) $this->actingAs($owner)
        ->get(route('students.show', [
            'school' => $schoolA->id,
            'student' => $seeded['student']->id,
            'tab' => 'guardians',
        ]))
        ->assertOk()
        ->getContent();

    expect($refreshedHtml)
        ->not->toContain($firstUrl)
        ->not->toContain($firstRawToken)
        ->toContain('Invite pending')
        ->toContain("data-test=\"regenerate-activation-link-{$seeded['guardian']->id}\"");

    // 2. Regenerate activation link revokes first token and displays a new one-time URL.
    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    $component->call('regenerateActivationLink', $seeded['guardian']->id)
        ->assertHasNoErrors()
        ->assertSet('showActivationLinkModal', true);

    $secondUrl = $component->get('generatedActivationUrl');
    $secondRawToken = basename((string) parse_url((string) $secondUrl, PHP_URL_PATH));

    expect($secondUrl)->toBeString()->not->toBe($firstUrl)
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($firstRawToken)))->toBeNull()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($secondRawToken)))->not->toBeNull();

    $component->call('resetActivationLinkModal');

    // 3. Connect mobile-only parent user (single school) -> Reset Password Link succeeds; multi-school fails cleanly.
    $parentUser = User::factory()->mobileOnly('+919876543210')->create();
    $parentMembershipA = Membership::factory()->active()->for($schoolA)->for($parentUser)->create();
    setPermissionsTeamId($schoolA->id);
    $parentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    $seeded['guardian']->forceFill(['user_id' => $parentUser->id])->save();

    // Also link sibling student in School A to verify multi-student unlink warning in modal.
    $siblingStudent = Student::factory()->for($schoolA)->create(['admission_no' => 'ADM-SIB-1']);
    StudentGuardian::factory()->for($schoolA)->for($siblingStudent)->for($seeded['guardian'])->primary()->create();

    CurrentSchool::set($schoolA);
    setPermissionsTeamId($schoolA->id);

    $connectedComponent = Livewire::actingAs($owner)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']])
        ->assertSee('Connected')
        ->assertSee('******3210')
        ->assertDontSee('9876543210'.'@') // ensures raw portal user mobile isn't leaked differently
        ->assertSee("data-test=\"reset-password-link-{$seeded['guardian']->id}\"", false)
        ->assertSee("data-test=\"unlink-portal-{$seeded['guardian']->id}\"", false);

    $connectedComponent->call('sendPortalInvite', $seeded['guardian']->id)
        ->assertHasNoErrors()
        ->assertSet('showActivationLinkModal', true)
        ->assertSet('activationLinkIsRecovery', true);

    $recoveryUrl = $connectedComponent->get('generatedActivationUrl');
    expect($recoveryUrl)->toBeString()->toContain('/invitations/');
    $connectedComponent->call('resetActivationLinkModal');

    // Make user active in School B too -> Reset password link refuses with clear server ValidationException error.
    $membershipB = Membership::factory()->active()->for($schoolB)->for($parentUser)->create();
    setPermissionsTeamId($schoolB->id);
    $parentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId($schoolA->id);

    $connectedComponent->call('sendPortalInvite', $seeded['guardian']->id)
        ->assertHasErrors(['guardian'])
        ->assertSet('showActivationLinkModal', false)
        ->assertSee('data-test="portal-action-error"', false);

    // 4. Open Unlink modal (shows multi-student warning) and unlink account cleanly without affecting School B.
    $connectedComponent->call('openUnlinkPortalModal', $seeded['guardian']->id)
        ->assertSet('showUnlinkPortalModal', true)
        ->assertSee('data-test="unlink-siblings-warning"', false)
        ->call('unlinkPortalAccount')
        ->assertHasNoErrors()
        ->assertSet('showUnlinkPortalModal', false)
        ->assertSee('Not enabled');

    expect($seeded['guardian']->fresh()?->user_id)->toBeNull()
        ->and($parentMembershipA->fresh()?->isDisabled())->toBeTrue()
        ->and($membershipB->fresh()?->isActive())->toBeTrue();
});

test('admin edits guardian via modal, keeps linked user contacts intact, and revokes open invitation when contact changes', function () {
    $school = School::factory()->active()->create();
    $admin = createGuardianUiMember($school, SchoolRole::Admin);
    $seeded = createGuardianUiStudent($school, [
        'name' => 'Old Father Name',
        'mobile' => '9876543210',
        'email' => 'old.father@example.com',
        'occupation' => 'Clerk',
    ]);

    $parentUser = createGuardianUiMember($school, SchoolRole::Parent, [
        'email' => 'portal.login@example.com',
        'mobile' => '+919999000011',
    ]);
    $seeded['guardian']->forceFill(['user_id' => $parentUser->id])->save();

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);

    $mother = Guardian::factory()->for($school)->create([
        'name' => 'Meena Patel',
        'mobile' => '9876543211',
        'email' => 'meena@example.com',
        'occupation' => 'Teacher',
    ]);
    StudentGuardian::factory()->for($school)->for($seeded['student'])->for($mother)->create([
        'relationship' => GuardianRelationship::Mother,
        'is_primary' => false,
    ]);
    [$motherInvite] = Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $mother->id,
        'name' => $mother->name,
        'email' => $mother->email,
        'mobile' => $mother->mobile,
        'role' => SchoolRole::Parent,
    ]);

    $component = Livewire::actingAs($admin)
        ->test(StudentsShowGuardians::class, ['student' => $seeded['student']]);

    // Connected guardian shows portal notice, enforces primary mobile, and leaves User login untouched.
    $component->call('openEditGuardianModal', $seeded['guardian']->id)
        ->assertSet('showEditGuardianModal', true)
        ->assertSee('data-test="edit-guardian-portal-notice"', false)
        ->set('edit_guardian_mobile', '')
        ->call('saveEditedGuardian')
        ->assertHasErrors(['edit_guardian_mobile'])
        ->set('edit_guardian_name', 'New Father Name')
        ->set('edit_guardian_mobile', '9876543299')
        ->set('edit_guardian_email', 'new.dir@example.com')
        ->set('edit_guardian_occupation', 'Architect')
        ->call('saveEditedGuardian')
        ->assertHasNoErrors()
        ->assertSet('showEditGuardianModal', false);

    expect($seeded['guardian']->fresh()?->name)->toBe('New Father Name')
        ->and($seeded['guardian']->fresh()?->mobile)->toBe('+919876543299')
        ->and($seeded['guardian']->fresh()?->email)->toBe('new.dir@example.com')
        ->and($seeded['guardian']->fresh()?->occupation)->toBe('Architect')
        ->and($parentUser->fresh()?->email)->toBe('portal.login@example.com')
        ->and($parentUser->fresh()?->mobile)->toBe('+919999000011');

    // Non-contact edit keeps mother's pending invitation alive.
    $component->call('openEditGuardianModal', $mother->id)
        ->assertDontSee('data-test="edit-guardian-portal-notice"', false)
        ->set('edit_guardian_name', 'Meena R. Patel')
        ->set('edit_guardian_occupation', 'Professor')
        ->call('saveEditedGuardian')
        ->assertHasNoErrors();

    expect($motherInvite->fresh()?->isPending())->toBeTrue();

    // Changing mobile revokes mother's pending invitation automatically.
    $component->call('openEditGuardianModal', $mother->id)
        ->set('edit_guardian_mobile', '9876543288')
        ->call('saveEditedGuardian')
        ->assertHasNoErrors()
        ->assertSee('Not enabled');

    expect($motherInvite->fresh()?->isRevoked())->toBeTrue();
});

test('rejects cross-school, cross-student IDOR, staff invitations, malformed ULIDs, and locked property tampering', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $ownerA = createGuardianUiMember($schoolA, SchoolRole::Owner);
    $seededA = createGuardianUiStudent($schoolA);
    $seededB = createGuardianUiStudent($schoolB);

    CurrentSchool::set($schoolB);
    [$foreignInvite] = Invitation::createWithToken([
        'school_id' => $schoolB->id,
        'guardian_id' => $seededB['guardian']->id,
        'name' => $seededB['guardian']->name,
        'mobile' => $seededB['guardian']->mobile,
        'role' => SchoolRole::Parent,
    ]);

    CurrentSchool::set($schoolA);
    $otherStudentInA = Student::factory()->for($schoolA)->create(['admission_no' => 'ADM-OTHER-1']);
    $otherGuardianInA = Guardian::factory()->for($schoolA)->create(['mobile' => '9876543290']);
    StudentGuardian::factory()->for($schoolA)->for($otherStudentInA)->for($otherGuardianInA)->primary()->create();
    [$otherStudentInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $otherGuardianInA->id,
        'name' => $otherGuardianInA->name,
        'mobile' => $otherGuardianInA->mobile,
        'role' => SchoolRole::Parent,
    ]);

    $staffInvitation = Invitation::factory()->for($schoolA)->pending()->create([
        'role' => SchoolRole::Teacher,
        'guardian_id' => null,
        'email' => 'teacher.invite@example.com',
    ]);

    setPermissionsTeamId($schoolA->id);

    foreach ([
        $seededB['guardian']->id,
        $otherGuardianInA->id,
        'not-a-ulid',
    ] as $targetGuardianId) {
        Livewire::actingAs($ownerA)
            ->test(StudentsShowGuardians::class, ['student' => $seededA['student']])
            ->call('sendPortalInvite', $targetGuardianId)
            ->assertNotFound();

        Livewire::actingAs($ownerA)
            ->test(StudentsShowGuardians::class, ['student' => $seededA['student']])
            ->call('regenerateActivationLink', $targetGuardianId)
            ->assertNotFound();

        Livewire::actingAs($ownerA)
            ->test(StudentsShowGuardians::class, ['student' => $seededA['student']])
            ->call('openUnlinkPortalModal', $targetGuardianId)
            ->assertNotFound();

        Livewire::actingAs($ownerA)
            ->test(StudentsShowGuardians::class, ['student' => $seededA['student']])
            ->call('openEditGuardianModal', $targetGuardianId)
            ->assertNotFound();
    }

    foreach ([
        $foreignInvite->id,
        $otherStudentInvite->id,
        $staffInvitation->id,
        'not-a-ulid',
    ] as $targetInviteId) {
        Livewire::actingAs($ownerA)
            ->test(StudentsShowGuardians::class, ['student' => $seededA['student']])
            ->call('resendPortalInvite', $targetInviteId)
            ->assertNotFound();

        Livewire::actingAs($ownerA)
            ->test(StudentsShowGuardians::class, ['student' => $seededA['student']])
            ->call('revokePortalInvite', $targetInviteId)
            ->assertNotFound();
    }

    expect($staffInvitation->fresh()?->isPending())->toBeTrue()
        ->and($otherStudentInvite->fresh()?->isPending())->toBeTrue()
        ->and($foreignInvite->fresh()?->isPending())->toBeTrue();

    foreach ([
        ['studentId', $otherStudentInA->id],
        ['editingGuardianId', $otherGuardianInA->id],
        ['unlinkingGuardianId', $otherGuardianInA->id],
        ['generatedActivationUrl', 'https://evil.example/invitations/fake'],
    ] as [$property, $value]) {
        expect(fn () => Livewire::actingAs($ownerA)
            ->test(StudentsShowGuardians::class, ['student' => $seededA['student']])
            ->set($property, $value))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    }
});

test('eager loading prevents N+1 queries with constant query count for 1 vs 3 guardians and integrates with Students Show', function () {
    $school = School::factory()->active()->create();
    $owner = createGuardianUiMember($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    $year = AcademicYear::factory()->for($school)->current()->create([
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
    ]);
    $schoolClass = SchoolClass::factory()->for($school)->create(['name' => 'Class 5']);
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    // Student with 1 guardian (connected user + open recovery link + sibling).
    $oneGuardianStudent = Student::factory()->for($school)->create(['admission_no' => 'Q-1']);
    $siblingOne = Student::factory()->for($school)->create(['admission_no' => 'Q-1-SIB']);
    Enrollment::factory()->for($school)->for($oneGuardianStudent)->forSection($section)->create(['enrolled_on' => '2026-04-01']);
    Enrollment::factory()->for($school)->for($siblingOne)->forSection($section)->create(['enrolled_on' => '2026-04-01']);

    $userOne = createGuardianUiMember($school, SchoolRole::Parent, ['email' => null, 'mobile' => '+919800000001']);
    $g1 = Guardian::factory()->for($school)->create(['user_id' => $userOne->id, 'mobile' => '9800000001']);
    StudentGuardian::factory()->for($school)->for($oneGuardianStudent)->for($g1)->primary()->create();
    StudentGuardian::factory()->for($school)->for($siblingOne)->for($g1)->primary()->create();
    Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $g1->id,
        'name' => $g1->name,
        'mobile' => $g1->mobile,
        'role' => SchoolRole::Parent,
    ]);

    // Student with 3 guardians (connected, pending email, pending mobile + siblings).
    $threeGuardianStudent = Student::factory()->for($school)->create(['admission_no' => 'Q-3']);
    $siblingThree = Student::factory()->for($school)->create(['admission_no' => 'Q-3-SIB']);
    Enrollment::factory()->for($school)->for($threeGuardianStudent)->forSection($section)->create(['enrolled_on' => '2026-04-01']);
    Enrollment::factory()->for($school)->for($siblingThree)->forSection($section)->create(['enrolled_on' => '2026-04-01']);

    $userThree = createGuardianUiMember($school, SchoolRole::Parent, ['email' => 'three.parent@example.com', 'mobile' => '+919800000002']);
    $ga = Guardian::factory()->for($school)->create(['user_id' => $userThree->id, 'mobile' => '9800000002']);
    $gb = Guardian::factory()->for($school)->create(['email' => 'gb.parent@example.com', 'mobile' => '9800000003']);
    $gc = Guardian::factory()->for($school)->create(['email' => null, 'mobile' => '9800000004']);

    StudentGuardian::factory()->for($school)->for($threeGuardianStudent)->for($ga)->primary()->create();
    StudentGuardian::factory()->for($school)->for($threeGuardianStudent)->for($gb)->create(['relationship' => GuardianRelationship::Mother, 'is_primary' => false]);
    StudentGuardian::factory()->for($school)->for($threeGuardianStudent)->for($gc)->create(['relationship' => GuardianRelationship::Guardian, 'is_primary' => false]);

    StudentGuardian::factory()->for($school)->for($siblingThree)->for($ga)->primary()->create();
    StudentGuardian::factory()->for($school)->for($siblingThree)->for($gb)->create(['relationship' => GuardianRelationship::Mother, 'is_primary' => false]);
    StudentGuardian::factory()->for($school)->for($siblingThree)->for($gc)->create(['relationship' => GuardianRelationship::Guardian, 'is_primary' => false]);

    Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $gb->id,
        'name' => $gb->name,
        'email' => $gb->email,
        'mobile' => $gb->mobile,
        'role' => SchoolRole::Parent,
    ]);
    Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $gc->id,
        'name' => $gc->name,
        'mobile' => $gc->mobile,
        'role' => SchoolRole::Parent,
    ]);

    setPermissionsTeamId($school->id);

    // Warm permission caches and verify Show\Index -> Guardians strict-mode mounting succeeds cleanly.
    Livewire::actingAs($owner)
        ->test(StudentsShow::class, ['student' => $threeGuardianStudent])
        ->call('setTab', 'guardians')
        ->assertSee('th***@example.com')
        ->assertSee('gb***@example.com');

    Livewire::actingAs($owner)
        ->test(StudentsShowGuardians::class, ['student' => $oneGuardianStudent]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::actingAs($owner)
        ->test(StudentsShowGuardians::class, ['student' => $oneGuardianStudent]);
    $oneGuardianQueries = count(DB::getQueryLog());

    DB::flushQueryLog();
    Livewire::actingAs($owner)
        ->test(StudentsShowGuardians::class, ['student' => $threeGuardianStudent]);
    $threeGuardianQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($threeGuardianQueries)
        ->toBe($oneGuardianQueries)
        ->toBeLessThanOrEqual(16);
});
