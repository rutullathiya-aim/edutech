<?php

use App\Actions\Guardians\InviteGuardianPortal;
use App\Actions\Guardians\RegenerateGuardianActivationLink;
use App\Actions\Guardians\ResendGuardianInvitation;
use App\Actions\Guardians\RevokeGuardianInvitation;
use App\Enums\GuardianRelationship;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\StudentStatus;
use App\Models\Activity;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Notifications\ParentInvitationNotification;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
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
 * @return array{user: User, membership: Membership}
 */
function createGuardianInviteMember(
    School $school,
    SchoolRole $role,
    array $userOverrides = [],
    MembershipStatus $status = MembershipStatus::Active,
): array {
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

    return ['user' => $user, 'membership' => $membership];
}

/**
 * Create a guardian attached to a student in the given school.
 *
 * @param  array<string, mixed>  $guardianOverrides
 */
function createLinkedGuardianInSchool(
    School $school,
    array $guardianOverrides = [],
    StudentStatus $studentStatus = StudentStatus::Active,
): Guardian {
    $student = Student::factory()->for($school)->create([
        'status' => $studentStatus,
    ]);

    $guardian = Guardian::factory()->for($school)->create($guardianOverrides);

    StudentGuardian::factory()
        ->for($school)
        ->for($student)
        ->for($guardian)
        ->primary()
        ->create(['relationship' => GuardianRelationship::Father]);

    return $guardian;
}

/**
 * Extract the raw token suffix from an activation URL.
 */
function extractRawTokenFromActivationUrl(string $activationUrl): string
{
    $path = parse_url($activationUrl, PHP_URL_PATH);
    expect($path)->toBeString();

    return basename((string) $path);
}

test('only StudentsManage (Owner/Admin) succeeds; Teacher/Accountant/Parent/Student and disabled members receive 403', function (SchoolRole $role) {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createGuardianInviteMember($school, SchoolRole::Owner);
    ['user' => $unauthorizedActor] = createGuardianInviteMember($school, $role);

    CurrentSchool::set($school);

    $emailGuardian = createLinkedGuardianInSchool($school, [
        'email' => 'parent.auth@example.com',
        'mobile' => '9876543210',
    ]);
    $mobileGuardian = createLinkedGuardianInSchool($school, [
        'email' => null,
        'mobile' => '9876543211',
    ]);

    $emailResult = app(InviteGuardianPortal::class)->handle($owner, $emailGuardian);
    $mobileResult = app(InviteGuardianPortal::class)->handle($owner, $mobileGuardian);

    expect(fn () => app(InviteGuardianPortal::class)->handle($unauthorizedActor, createLinkedGuardianInSchool($school)))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(ResendGuardianInvitation::class)->handle($unauthorizedActor, $emailResult['invitation']))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(RegenerateGuardianActivationLink::class)->handle($unauthorizedActor, $mobileGuardian))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(RevokeGuardianInvitation::class)->handle($unauthorizedActor, $mobileResult['invitation']))
        ->toThrow(AuthorizationException::class);
})->with([
    'Teacher' => [SchoolRole::Teacher],
    'Accountant' => [SchoolRole::Accountant],
    'Parent' => [SchoolRole::Parent],
    'Student' => [SchoolRole::Student],
]);

test('Admin can manage guardian invitations, disabled Admin is blocked, and cross-school or staff invitations fail with 404', function () {
    Notification::fake();

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $adminA] = createGuardianInviteMember($schoolA, SchoolRole::Admin);
    ['user' => $disabledAdminA] = createGuardianInviteMember($schoolA, SchoolRole::Admin, [], MembershipStatus::Disabled);
    ['user' => $ownerB] = createGuardianInviteMember($schoolB, SchoolRole::Owner);

    CurrentSchool::set($schoolB);
    $foreignGuardian = createLinkedGuardianInSchool($schoolB, [
        'email' => null,
        'mobile' => '9876500002',
    ]);
    $foreignInviteResult = app(InviteGuardianPortal::class)->handle($ownerB, $foreignGuardian);

    CurrentSchool::set($schoolA);
    $guardianA = createLinkedGuardianInSchool($schoolA, [
        'email' => null,
        'mobile' => '9876500001',
    ]);
    $staffInvitation = Invitation::factory()->for($schoolA)->pending()->create([
        'role' => SchoolRole::Teacher,
        'guardian_id' => null,
        'email' => 'teacher.staff@example.com',
    ]);

    // Admin succeeds on initial link, regenerate, and revoke.
    $invited = app(InviteGuardianPortal::class)->handle($adminA, $guardianA);
    expect($invited['channel'])->toBe('link');

    $regenerated = app(RegenerateGuardianActivationLink::class)->handle($adminA, $guardianA);
    expect($regenerated['invitation']->id)->not->toBe($invited['invitation']->id);

    $revoked = app(RevokeGuardianInvitation::class)->handle($adminA, $regenerated['invitation']);
    expect($revoked->isRevoked())->toBeTrue();

    // Disabled Admin cannot act.
    expect(fn () => app(InviteGuardianPortal::class)->handle($disabledAdminA, $guardianA))
        ->toThrow(AuthorizationException::class);

    // Cross-school Guardian & Invitation return ModelNotFoundException.
    expect(fn () => app(InviteGuardianPortal::class)->handle($adminA, $foreignGuardian))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => app(RegenerateGuardianActivationLink::class)->handle($adminA, $foreignGuardian))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => app(ResendGuardianInvitation::class)->handle($adminA, $foreignInviteResult['invitation']))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => app(RevokeGuardianInvitation::class)->handle($adminA, $foreignInviteResult['invitation']))
        ->toThrow(ModelNotFoundException::class);

    // Staff invitation in the SAME school cannot be mutated via guardian actions.
    expect(fn () => app(ResendGuardianInvitation::class)->handle($adminA, $staffInvitation))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => app(RevokeGuardianInvitation::class)->handle($adminA, $staffInvitation))
        ->toThrow(ModelNotFoundException::class);
    expect($staffInvitation->fresh()?->isPending())->toBeTrue();
});

test('rejects orphaned guardian and guardian without email or mobile, while allowing guardians of Left and PassedOut students', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createGuardianInviteMember($school, SchoolRole::Owner);
    CurrentSchool::set($school);

    $orphanedGuardian = Guardian::factory()->for($school)->create([
        'email' => 'orphan@example.com',
        'mobile' => '9876543210',
    ]);

    $contactlessGuardian = createLinkedGuardianInSchool($school, [
        'email' => null,
        'mobile' => null,
    ]);

    $leftStudentGuardian = createLinkedGuardianInSchool(
        $school,
        ['email' => 'left.parent@example.com', 'mobile' => '9876543212'],
        StudentStatus::Left,
    );

    $passedOutGuardian = createLinkedGuardianInSchool(
        $school,
        ['email' => null, 'mobile' => '9876543213'],
        StudentStatus::PassedOut,
    );

    $inviteAction = app(InviteGuardianPortal::class);

    expect(fn () => $inviteAction->handle($owner, $orphanedGuardian))
        ->toThrow(ValidationException::class);

    expect(fn () => app(RegenerateGuardianActivationLink::class)->handle($owner, $orphanedGuardian))
        ->toThrow(ValidationException::class);

    expect(fn () => $inviteAction->handle($owner, $contactlessGuardian))
        ->toThrow(ValidationException::class);

    $leftResult = $inviteAction->handle($owner, $leftStudentGuardian);
    expect($leftResult['channel'])->toBe('email')
        ->and($leftResult['is_recovery'])->toBeFalse();

    $passedOutResult = $inviteAction->handle($owner, $passedOutGuardian);
    expect($passedOutResult['channel'])->toBe('link')
        ->and($passedOutResult['is_recovery'])->toBeFalse();
});

test('email-equipped guardian queues encrypted ParentInvitationNotification via afterCommit, stores contact snapshot, and handles expired invites cleanly', function () {
    Notification::fake();

    $school = School::factory()->active()->create(['name' => 'Saraswati Vidyalaya']);
    ['user' => $owner] = createGuardianInviteMember($school, SchoolRole::Owner);
    CurrentSchool::set($school);

    $guardian = createLinkedGuardianInSchool($school, [
        'name' => 'Meera Joshi',
        'email' => 'MEERA.SECRET@Example.com',
        'mobile' => '9876543210',
    ]);

    $result = app(InviteGuardianPortal::class)->handle($owner, $guardian);

    expect($result['channel'])->toBe('email')
        ->and($result['activation_url'])->toBeNull()
        ->and($result['is_recovery'])->toBeFalse()
        ->and($result['invitation']->school_id)->toBe($school->id)
        ->and($result['invitation']->guardian_id)->toBe($guardian->id)
        ->and($result['invitation']->role)->toBe(SchoolRole::Parent)
        ->and($result['invitation']->email)->toBe('meera.secret@example.com')
        ->and($result['invitation']->mobile)->toBe('+919876543210')
        ->and($result['invitation']->invited_by)->toBe($owner->id);

    $sentRawToken = null;
    Notification::assertSentOnDemand(
        ParentInvitationNotification::class,
        function (ParentInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$sentRawToken): bool {
            expect($notification)->toBeInstanceOf(ShouldQueue::class)
                ->and($notification)->toBeInstanceOf(ShouldQueueAfterCommit::class)
                ->and($notification)->toBeInstanceOf(ShouldBeEncrypted::class)
                ->and($channels)->toBe(['mail'])
                ->and($notifiable->routes['mail'] ?? null)->toBe('meera.secret@example.com');

            $sentRawToken = $notification->rawToken;
            $mail = $notification->toMail($notifiable);
            $rendered = implode(' ', [...$mail->introLines, (string) $mail->actionUrl, (string) $mail->subject]);

            expect($mail->subject)->toContain('Saraswati Vidyalaya')
                ->and($rendered)->toContain('Saraswati Vidyalaya')
                ->and($mail->actionUrl)->toContain('/invitations/'.$sentRawToken)
                ->and($rendered)->not->toContain('meera.secret@example.com')
                ->and($rendered)->not->toContain('9876543210');

            return true;
        },
    );

    expect($sentRawToken)->toBeString()
        ->and(strlen((string) $sentRawToken))->toBe(40)
        ->and($result['invitation']->token_hash)->toBe(hash('sha256', (string) $sentRawToken))
        ->and($result['invitation']->token_hash)->not->toBe($sentRawToken);

    // Calling InviteGuardianPortal again while pending rejects cleanly.
    expect(fn () => app(InviteGuardianPortal::class)->handle($owner, $guardian))
        ->toThrow(ValidationException::class);

    // Audit log uses masked contacts only and never leaks tokens.
    $audit = Activity::where('event', 'guardian_portal_invited')
        ->where('subject_id', $result['invitation']->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->log_name)->toBe('guardian')
        ->and($audit?->school_id)->toBe($school->id);

    $serializedAudits = json_encode(
        Activity::where('subject_type', Invitation::class)->get()->toArray(),
    );
    expect($serializedAudits)->not->toContain((string) $sentRawToken)
        ->and($serializedAudits)->not->toContain($result['invitation']->token_hash)
        ->and($serializedAudits)->not->toContain('meera.secret@example.com')
        ->and($serializedAudits)->not->toContain('9876543210');

    // Expired open invite is automatically revoked so re-inviting succeeds without unique index collision.
    $result['invitation']->forceFill(['expires_at' => now()->subMinute()])->save();

    $reinvited = app(InviteGuardianPortal::class)->handle($owner, $guardian);
    expect($result['invitation']->fresh()?->isRevoked())->toBeTrue()
        ->and($result['invitation']->fresh()?->open_flag)->toBeNull()
        ->and($reinvited['invitation']->id)->not->toBe($result['invitation']->id)
        ->and($reinvited['invitation']->isPending())->toBeTrue();

    // Open staff invitation sharing the same email in the school is rejected cleanly without mutating staff invites.
    $collidingEmail = 'shared.staff.parent@example.com';
    $staffInvite = Invitation::factory()->for($school)->pending()->create([
        'role' => SchoolRole::Teacher,
        'guardian_id' => null,
        'email' => $collidingEmail,
    ]);
    $collidingGuardian = createLinkedGuardianInSchool($school, [
        'email' => $collidingEmail,
        'mobile' => '9876543277',
    ]);

    expect(fn () => app(InviteGuardianPortal::class)->handle($owner, $collidingGuardian))
        ->toThrow(ValidationException::class);
    expect($staffInvite->fresh()?->isPending())->toBeTrue();
});

test('sends no ParentInvitationNotification if the transaction rolls back', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createGuardianInviteMember($school, SchoolRole::Owner);
    CurrentSchool::set($school);

    $rollbackGuardian = createLinkedGuardianInSchool($school, [
        'email' => 'rollback.parent@example.com',
        'mobile' => '9876543299',
    ]);

    $shouldFailAudit = true;
    Activity::creating(function () use (&$shouldFailAudit): bool {
        if ($shouldFailAudit) {
            throw new RuntimeException('Simulated audit failure');
        }

        return true;
    });

    try {
        expect(fn () => app(InviteGuardianPortal::class)->handle($owner, $rollbackGuardian))
            ->toThrow(RuntimeException::class);

        expect(Invitation::count())->toBe(0);
        Notification::assertNothingSent();
    } finally {
        $shouldFailAudit = false;
    }
});

test('queues ParentInvitationNotification encrypted onto the database queue without leaking tokens or emails', function () {
    config(['queue.default' => 'database']);

    $school = School::factory()->active()->create();
    ['user' => $owner] = createGuardianInviteMember($school, SchoolRole::Owner);
    CurrentSchool::set($school);

    $queuedGuardian = createLinkedGuardianInSchool($school, [
        'name' => 'Secret Parent Name',
        'email' => 'secret.parent@example.com',
        'mobile' => '9876543288',
    ]);

    $result = app(InviteGuardianPortal::class)->handle($owner, $queuedGuardian);

    $job = DB::table('jobs')->latest('id')->first();
    expect($job)->not->toBeNull()
        ->and((string) $job->payload)->not->toContain('secret.parent@example.com')
        ->and((string) $job->payload)->not->toContain('Secret Parent Name')
        ->and((string) $job->payload)->not->toContain($result['invitation']->token_hash);
});

test('mobile-only guardian sends no email, stores SHA-256 token bound to guardian_id and mobile, and returns single-use activation_url', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = createGuardianInviteMember($school, SchoolRole::Owner);
    CurrentSchool::set($school);

    $guardian = createLinkedGuardianInSchool($school, [
        'name' => 'Ramesh Patel',
        'email' => null,
        'mobile' => '98765 43210',
    ]);

    $result = app(InviteGuardianPortal::class)->handle($owner, $guardian);

    Notification::assertNothingSent();

    expect($result['channel'])->toBe('link')
        ->and($result['is_recovery'])->toBeFalse()
        ->and($result['activation_url'])->toBeString();

    $rawToken = extractRawTokenFromActivationUrl((string) $result['activation_url']);

    expect($result['activation_url'])->toBe(route('invitations.show', ['token' => $rawToken]))
        ->and($result['invitation']->guardian_id)->toBe($guardian->id)
        ->and($result['invitation']->email)->toBeNull()
        ->and($result['invitation']->mobile)->toBe('+919876543210')
        ->and($result['invitation']->role)->toBe(SchoolRole::Parent)
        ->and($result['invitation']->token_hash)->toBe(hash('sha256', $rawToken))
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($rawToken))?->id)->toBe($result['invitation']->id);

    $serializedAudits = json_encode(
        Activity::where('subject_type', Invitation::class)->get()->toArray(),
    );
    expect($serializedAudits)->not->toContain($rawToken)
        ->and($serializedAudits)->not->toContain($result['invitation']->token_hash)
        ->and($serializedAudits)->not->toContain('9876543210')
        ->and($serializedAudits)->toContain('******3210');

    // Pending mobile invite also blocks duplicate InviteGuardianPortal call until expired/revoked.
    expect(fn () => app(InviteGuardianPortal::class)->handle($owner, $guardian))
        ->toThrow(ValidationException::class);
});

test('linked guardian guards allow single-school recovery for disabled former staff, reject email-equipped users, allow single-school mobile-only recovery, and block multi-school mobile-only recovery', function () {
    Notification::fake();

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $ownerA] = createGuardianInviteMember($schoolA, SchoolRole::Owner);
    CurrentSchool::set($schoolA);

    $inviteAction = app(InviteGuardianPortal::class);

    // 1a. Linked user is Disabled former Staff (has disabled staff_profile): single-school recovery link is allowed and leaves staff_profile disabled.
    ['user' => $disabledStaffUser, 'membership' => $disabledStaffMembership] = createGuardianInviteMember(
        $schoolA,
        SchoolRole::Teacher,
        ['email' => null, 'mobile' => '+919876500010', 'password' => null],
        MembershipStatus::Disabled,
    );
    $disabledStaffGuardian = createLinkedGuardianInSchool($schoolA, [
        'user_id' => $disabledStaffUser->id,
        'email' => null,
        'mobile' => '+919876500010',
    ]);
    $disabledStaffRecovery = $inviteAction->handle($ownerA, $disabledStaffGuardian);
    expect($disabledStaffRecovery['channel'])->toBe('link')
        ->and($disabledStaffRecovery['is_recovery'])->toBeTrue()
        ->and($disabledStaffRecovery['activation_url'])->toBeString()
        ->and(StaffProfile::query()->where('membership_id', $disabledStaffMembership->id)->count())->toBe(1)
        ->and($disabledStaffMembership->fresh()?->staffProfile?->isDisabled())->toBeTrue()
        ->and($disabledStaffMembership->fresh()?->staffProfile?->disabled_roles)->toBe([SchoolRole::Teacher->value]);

    // 1b. Linked user is a disabled former staff member with no staff_profile who is still a class teacher: single-school recovery link is allowed.
    $linkedDataUser = User::factory()->mobileOnly('+919876500011')->create();
    $linkedDataMembership = Membership::factory()->disabled()->for($schoolA)->for($linkedDataUser)->create();
    Section::factory()->for($schoolA)->create([
        'class_teacher_user_id' => $linkedDataUser->id,
    ]);
    $linkedDataGuardian = createLinkedGuardianInSchool($schoolA, [
        'user_id' => $linkedDataUser->id,
        'email' => null,
        'mobile' => '+919876500011',
    ]);
    $linkedDataRecovery = $inviteAction->handle($ownerA, $linkedDataGuardian);
    expect($linkedDataRecovery['channel'])->toBe('link')
        ->and($linkedDataRecovery['is_recovery'])->toBeTrue()
        ->and(StaffProfile::query()->where('membership_id', $linkedDataMembership->id)->count())->toBe(0);

    // 2. Linked user has email !== null (active): rejects (use Forgot Password).
    ['user' => $emailUser] = createGuardianInviteMember($schoolA, SchoolRole::Parent, [
        'email' => 'linked.email@example.com',
        'mobile' => '+919876500012',
    ]);
    $emailLinkedGuardian = createLinkedGuardianInSchool($schoolA, [
        'user_id' => $emailUser->id,
        'email' => 'linked.email@example.com',
        'mobile' => '+919876500012',
    ]);
    expect(fn () => $inviteAction->handle($ownerA, $emailLinkedGuardian))
        ->toThrow(ValidationException::class);

    // 3. Linked user is single-school mobile-only (user.email === null, activeSchools == 1):
    //    revokes stale open invite and returns recovery link using user->mobile.
    ['user' => $singleSchoolMobileUser] = createGuardianInviteMember($schoolA, SchoolRole::Parent, [
        'email' => null,
        'email_verified_at' => null,
        'mobile' => '+919876500013',
        'mobile_verified_at' => now(),
        'password' => null,
    ]);
    // Also add a disabled membership in School B to confirm activeSchools() ignores disabled schools.
    Membership::factory()->disabled()->for($schoolB)->for($singleSchoolMobileUser)->create();
    setPermissionsTeamId($schoolB->id);
    $singleSchoolMobileUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    $recoveryGuardian = createLinkedGuardianInSchool($schoolA, [
        'user_id' => $singleSchoolMobileUser->id,
        'email' => 'directory.only@example.com',
        'mobile' => '+919876500099',
    ]);

    [$staleInvite, $staleToken] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $recoveryGuardian->id,
        'name' => $recoveryGuardian->name,
        'mobile' => '+919876500013',
        'role' => SchoolRole::Parent,
    ]);

    $recoveryResult = $inviteAction->handle($ownerA, $recoveryGuardian);

    Notification::assertNothingSent();

    expect($staleInvite->fresh()?->isRevoked())->toBeTrue()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($staleToken)))->toBeNull()
        ->and($recoveryResult['channel'])->toBe('link')
        ->and($recoveryResult['is_recovery'])->toBeTrue()
        ->and($recoveryResult['activation_url'])->toBeString()
        ->and($recoveryResult['invitation']->email)->toBeNull()
        ->and($recoveryResult['invitation']->mobile)->toBe('+919876500013')
        ->and($recoveryResult['invitation']->guardian_id)->toBe($recoveryGuardian->id);

    $recoveryRawToken = extractRawTokenFromActivationUrl((string) $recoveryResult['activation_url']);
    expect($recoveryResult['activation_url'])->toBe(route('invitations.show', ['token' => $recoveryRawToken]))
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($recoveryRawToken))?->id)->toBe($recoveryResult['invitation']->id);

    $recoveryAudit = Activity::where('event', 'guardian_recovery_issued')
        ->where('subject_id', $recoveryResult['invitation']->id)
        ->first();
    expect($recoveryAudit)->not->toBeNull()
        ->and($recoveryAudit?->log_name)->toBe('guardian');

    // RegenerateGuardianActivationLink also works for eligible single-school recovery, revoking prior recovery token.
    $regeneratedRecovery = app(RegenerateGuardianActivationLink::class)->handle($ownerA, $recoveryGuardian);
    $regeneratedRecoveryToken = extractRawTokenFromActivationUrl($regeneratedRecovery['activation_url']);
    expect($recoveryResult['invitation']->fresh()?->isRevoked())->toBeTrue()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($recoveryRawToken)))->toBeNull()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($regeneratedRecoveryToken))?->id)->toBe($regeneratedRecovery['invitation']->id)
        ->and($regeneratedRecovery['invitation']->mobile)->toBe('+919876500013');

    // 4. Linked mobile-only user active in >1 school: rejects recovery link cleanly.
    $multiSchoolUser = User::factory()->mobileOnly('+919876500014')->create();
    Membership::factory()->active()->for($schoolA)->for($multiSchoolUser)->create();
    Membership::factory()->active()->for($schoolB)->for($multiSchoolUser)->create();
    setPermissionsTeamId($schoolA->id);
    $multiSchoolUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId($schoolB->id);
    $multiSchoolUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    $multiSchoolGuardian = createLinkedGuardianInSchool($schoolA, [
        'user_id' => $multiSchoolUser->id,
        'email' => null,
        'mobile' => '+919876500014',
    ]);

    expect(fn () => $inviteAction->handle($ownerA, $multiSchoolGuardian))
        ->toThrow(ValidationException::class);

    // Also rejected via RegenerateGuardianActivationLink.
    expect(fn () => app(RegenerateGuardianActivationLink::class)->handle($ownerA, $multiSchoolGuardian))
        ->toThrow(ValidationException::class);
});

test('recovery link generation rejects mobile-only user disabled in current school when active in another school without consuming daily quota', function () {
    Notification::fake();

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    ['user' => $ownerA] = createGuardianInviteMember($schoolA, SchoolRole::Owner);
    CurrentSchool::set($schoolA);

    $mobileUser = User::factory()->mobileOnly('+919876500025')->create();
    Membership::factory()->disabled()->for($schoolA)->for($mobileUser)->create();
    Membership::factory()->active()->for($schoolB)->for($mobileUser)->create();
    setPermissionsTeamId($schoolA->id);
    $mobileUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId($schoolB->id);
    $mobileUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    $guardianA = createLinkedGuardianInSchool($schoolA, [
        'user_id' => $mobileUser->id,
        'email' => null,
        'mobile' => '+919876500025',
    ]);

    expect(fn () => app(InviteGuardianPortal::class)->handle($ownerA, $guardianA))
        ->toThrow(ValidationException::class);

    expect(fn () => app(RegenerateGuardianActivationLink::class)->handle($ownerA, $guardianA))
        ->toThrow(ValidationException::class);

    expect(Invitation::where('school_id', $schoolA->id)->count())->toBe(0);
    Notification::assertNothingSent();
});

test('shared daily limit, resend cooldown, regenerate revoking prior token, and revoke behavior', function () {
    Notification::fake();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17 12:00:00', 'Asia/Kolkata'));

    $school = School::factory()->active()->create();
    $otherSchool = School::factory()->active()->create();
    ['user' => $owner] = createGuardianInviteMember($school, SchoolRole::Owner);
    ['user' => $otherOwner] = createGuardianInviteMember($otherSchool, SchoolRole::Owner);

    CurrentSchool::set($school);

    // Seed 50 staff invitations today — they must NOT consume the guardian Parent quota (BUG-8).
    Invitation::factory()->count(50)->for($school)->create([
        'guardian_id' => null,
        'role' => SchoolRole::Teacher,
        'created_at' => now(),
    ]);

    // Seed 49 guardian Parent invitations created today in School A to verify the 50/day guardian limit.
    $seededGuardians = Guardian::factory()->count(49)->for($school)->create();
    foreach ($seededGuardians as $seededGuardian) {
        Invitation::factory()->for($school)->create([
            'guardian_id' => $seededGuardian->id,
            'role' => SchoolRole::Parent,
            'created_at' => now(),
        ]);
    }

    $emailGuardian = createLinkedGuardianInSchool($school, [
        'email' => 'fiftieth.parent@example.com',
        'mobile' => '9876543210',
    ]);
    $mobileGuardian = createLinkedGuardianInSchool($school, [
        'email' => null,
        'mobile' => '9876543211',
    ]);

    // 50th invite in School A succeeds.
    $emailInviteResult = app(InviteGuardianPortal::class)->handle($owner, $emailGuardian);
    $emailInvitation = $emailInviteResult['invitation'];
    $firstHash = $emailInvitation->token_hash;

    // 51st invite in School A is refused for both InviteGuardianPortal and RegenerateGuardianActivationLink.
    expect(fn () => app(InviteGuardianPortal::class)->handle($owner, $mobileGuardian))
        ->toThrow(ValidationException::class);
    expect(fn () => app(RegenerateGuardianActivationLink::class)->handle($owner, $mobileGuardian))
        ->toThrow(ValidationException::class);

    // Another school still has its own daily allowance.
    CurrentSchool::set($otherSchool);
    $otherGuardian = createLinkedGuardianInSchool($otherSchool, [
        'email' => null,
        'mobile' => '9876543212',
    ]);
    $otherInviteResult = app(InviteGuardianPortal::class)->handle($otherOwner, $otherGuardian);
    expect($otherInviteResult['invitation']->school_id)->toBe($otherSchool->id);

    // Switch back to School A.
    CurrentSchool::set($school);

    $resendAction = app(ResendGuardianInvitation::class);
    $regenerateAction = app(RegenerateGuardianActivationLink::class);
    $revokeAction = app(RevokeGuardianInvitation::class);

    // Resend within cooldown (30s) is refused.
    CarbonImmutable::setTestNow(now()->addSeconds(30));
    expect(fn () => $resendAction->handle($owner, $emailInvitation))
        ->toThrow(ValidationException::class);

    // Resend after cooldown (61s) rotates token, extends expiry, and sends email.
    CarbonImmutable::setTestNow(now()->addSeconds(61));
    $previousExpiry = $emailInvitation->expires_at;
    $resent = $resendAction->handle($owner, $emailInvitation);

    expect($resent->token_hash)->not->toBe($firstHash)
        ->and($resent->expires_at?->gt($previousExpiry))->toBeTrue();

    // Resend also succeeds on an expired open email invitation, restoring a future expiry.
    $resent->forceFill(['expires_at' => now()->subHour()])->save();
    CarbonImmutable::setTestNow(now()->addSeconds(61));
    $resent = $resendAction->handle($owner, $resent);

    expect($resent->isPending())->toBeTrue();

    $resentRawToken = null;
    Notification::assertSentOnDemand(
        ParentInvitationNotification::class,
        function (ParentInvitationNotification $notification) use (&$resentRawToken, $resent): bool {
            if (Invitation::hashToken($notification->rawToken) === $resent->token_hash) {
                $resentRawToken = $notification->rawToken;

                return true;
            }

            return false;
        },
    );

    expect($resentRawToken)->not->toBeNull()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken((string) $resentRawToken))?->id)->toBe($emailInvitation->id);

    // RegenerateGuardianActivationLink rejects email-equipped guardians.
    expect(fn () => $regenerateAction->handle($owner, $emailGuardian))
        ->toThrow(ValidationException::class);

    // Advance to next IST day so daily limit resets and test mobile regenerate + revoke.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 09:00:00', 'Asia/Kolkata'));

    $mobileInitial = app(InviteGuardianPortal::class)->handle($owner, $mobileGuardian);
    $firstMobileToken = extractRawTokenFromActivationUrl((string) $mobileInitial['activation_url']);

    // ResendGuardianInvitation refuses mobile-only invitation (instructs to regenerate activation link).
    expect(fn () => $resendAction->handle($owner, $mobileInitial['invitation']))
        ->toThrow(ValidationException::class);

    // Regenerate revokes prior pending invitation and issues a new token.
    $regenerated = $regenerateAction->handle($owner, $mobileGuardian);
    $secondMobileToken = extractRawTokenFromActivationUrl($regenerated['activation_url']);

    expect($mobileInitial['invitation']->fresh()?->isRevoked())->toBeTrue()
        ->and($mobileInitial['invitation']->fresh()?->open_flag)->toBeNull()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($firstMobileToken)))->toBeNull()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($secondMobileToken))?->id)->toBe($regenerated['invitation']->id);

    // RevokeGuardianInvitation revokes open invite and blocks subsequent resend.
    $revoked = $revokeAction->handle($owner, $regenerated['invitation']);
    expect($revoked->isRevoked())->toBeTrue()
        ->and($revoked->fresh()?->open_flag)->toBeNull()
        ->and(Invitation::findPendingByTokenHash(Invitation::hashToken($secondMobileToken)))->toBeNull();

    // Revoking again is idempotent and does not fail.
    $revokedAgain = $revokeAction->handle($owner, $revoked);
    expect($revokedAgain->isRevoked())->toBeTrue();

    // Resending a revoked email invitation fails cleanly.
    $revokeEmail = $revokeAction->handle($owner, $resent);
    expect($revokeEmail->isRevoked())->toBeTrue();
    CarbonImmutable::setTestNow(now()->addSeconds(61));
    expect(fn () => $resendAction->handle($owner, $revokeEmail))
        ->toThrow(ValidationException::class);

    // Revoking an accepted invitation fails cleanly.
    $acceptedInvite = Invitation::factory()->for($school)->accepted()->create([
        'guardian_id' => $emailGuardian->id,
        'role' => SchoolRole::Parent,
    ]);
    expect(fn () => $revokeAction->handle($owner, $acceptedInvite))
        ->toThrow(ValidationException::class);
    expect(fn () => $resendAction->handle($owner, $acceptedInvite))
        ->toThrow(ValidationException::class);

    // Confirm audit log never exposes raw tokens or unmasked contacts.
    $revokeAudit = Activity::where('event', 'guardian_invitation_revoked')
        ->where('subject_id', $revoked->id)
        ->first();
    expect($revokeAudit)->not->toBeNull()
        ->and($revokeAudit?->log_name)->toBe('guardian')
        ->and($revokeAudit?->properties?->get('contact'))->toBe('******3211');

    $allAuditsJson = json_encode(
        Activity::where('subject_type', Invitation::class)->get()->toArray(),
    );
    expect($allAuditsJson)->not->toContain($firstMobileToken)
        ->and($allAuditsJson)->not->toContain($secondMobileToken)
        ->and($allAuditsJson)->not->toContain((string) $resentRawToken)
        ->and($allAuditsJson)->not->toContain('fiftieth.parent@example.com')
        ->and($allAuditsJson)->not->toContain('9876543211');
});
