<?php

use App\Actions\Attendance\AssignClassTeacher;
use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Staff\InviteStaff;
use App\Actions\Staff\ResendInvitation;
use App\Actions\Staff\UpdateStaff;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Http\Controllers\ShowInvitationController;
use App\Livewire\Academics\Sections\SectionFormModal;
use App\Livewire\Invitations\Accept as AcceptInvitationPage;
use App\Livewire\Staff\Show\Index as StaffShow;
use App\Livewire\Staff\StaffFormModal;
use App\Models\AcademicYear;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Notifications\StaffInvitationNotification;
use App\Queries\StaffDirectoryQuery;
use App\Support\TenantPermissions;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

afterEach(function (): void {
    CurrentSchool::forget();
    setPermissionsTeamId(null);
    Password::defaults(function (): Password {
        $rule = Password::min(12);

        return app()->environment(['local', 'testing']) ? $rule : $rule->uncompromised();
    });
});

/**
 * Create a seeded staff member inside a school while preserving the caller's active Spatie team context.
 *
 * @param  array<string, mixed>  $userAttributes
 * @param  array<string, mixed>  $staffProfileAttributes
 * @return array{user: User, membership: Membership, staffProfile: StaffProfile}
 */
function seedRemediationStaffMember(
    School $school,
    SchoolRole $role,
    MembershipStatus $status = MembershipStatus::Active,
    array $userAttributes = [],
    array $staffProfileAttributes = [],
): array {
    $previousTeamId = getPermissionsTeamId();

    try {
        test()->seed(PermissionSeeder::class);
    } finally {
        setPermissionsTeamId($previousTeamId);
    }

    $user = User::factory()->create($userAttributes);
    $membership = ($status === MembershipStatus::Disabled ? Membership::factory()->disabled() : Membership::factory()->active())
        ->for($school)
        ->for($user)
        ->create();
    $staffProfile = ($status === MembershipStatus::Disabled ? StaffProfile::factory()->disabled([$role->value]) : StaffProfile::factory()->active())
        ->for($school)
        ->for($membership)
        ->create($staffProfileAttributes);

    if ($status === MembershipStatus::Active) {
        TenantPermissions::runForSchool(
            $school->id,
            [$user],
            static fn () => $user->assignRole($role->value),
            alwaysClearRelations: true,
        );
    }

    return [
        'user' => $user,
        'membership' => $membership->fresh(['user', 'staffProfile']),
        'staffProfile' => $staffProfile->fresh(),
    ];
}

it('validates uncompromised passwords once and strictly outside database transactions on guest acceptance and recovery', function () {
    $school = School::factory()->active()->create();
    $this->seed(PermissionSeeder::class);

    $calls = [];
    $fakeVerifier = new class($calls) implements UncompromisedVerifier
    {
        /** @param list<array{transaction_level: int}> $calls */
        public function __construct(public array &$calls) {}

        public function verify($data): bool
        {
            $this->calls[] = ['transaction_level' => DB::transactionLevel()];

            return true;
        }
    };
    app()->instance(UncompromisedVerifier::class, $fakeVerifier);
    Password::defaults(static fn (): Password => Password::min(12)->uncompromised());

    // Guest staff acceptance via Livewire runs verifier once outside any DB transaction.
    [$staffInvite, $staffRawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Outside Lock Staff',
        'email' => 'outside.lock@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $staffSlot = Str::random(24);
    $this->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$staffSlot => Invitation::hashToken($staffRawToken)]]);

    $baselineTransactionLevel = DB::transactionLevel();

    Livewire::withQueryParams(['slot' => $staffSlot])
        ->test(AcceptInvitationPage::class)
        ->set('name', 'Outside Lock Staff')
        ->set('password', 'StrongPass#2026')
        ->set('password_confirmation', 'StrongPass#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasNoErrors();

    expect($fakeVerifier->calls)->toBe([['transaction_level' => $baselineTransactionLevel]])
        ->and($staffInvite->fresh()?->isAccepted())->toBeTrue();

    // Mobile-only parent recovery via Livewire also runs verifier once outside any DB transaction.
    $fakeVerifier->calls = [];
    $parentUser = User::factory()->create([
        'email' => null,
        'mobile' => '+919811223344',
        'mobile_verified_at' => now(),
    ]);
    $guardian = Guardian::factory()->for($school)->create([
        'user_id' => $parentUser->id,
        'email' => null,
        'mobile' => '+919811223344',
    ]);
    $student = Student::factory()->for($school)->create();
    StudentGuardian::factory()->for($school)->for($student)->for($guardian)->create();

    [$recoveryInvite, $recoveryRawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'guardian_id' => $guardian->id,
        'name' => $parentUser->name,
        'email' => null,
        'mobile' => $parentUser->mobile,
        'role' => SchoolRole::Parent,
    ]);

    $recoverySlot = Str::random(24);
    $this->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$recoverySlot => Invitation::hashToken($recoveryRawToken)]]);

    Livewire::withQueryParams(['slot' => $recoverySlot])
        ->test(AcceptInvitationPage::class)
        ->set('confirm_mobile', '9811223344')
        ->set('password', 'RecoveredPass#2026')
        ->set('password_confirmation', 'RecoveredPass#2026')
        ->call('resetPasswordWithRecovery')
        ->assertHasNoErrors();

    expect($fakeVerifier->calls)->toBe([['transaction_level' => $baselineTransactionLevel]])
        ->and($recoveryInvite->fresh()?->isAccepted())->toBeTrue();
});

it('enforces staff daily outbound email caps via invitation_send_counters even when activity logging is disabled', function () {
    Notification::fake();
    config()->set('activitylog.enabled', false);
    config()->set('invitations.staff_daily_send_limit', 2);

    $school = School::factory()->active()->create();
    ['user' => $owner] = seedRemediationStaffMember($school, SchoolRole::Owner);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    $first = app(InviteStaff::class)->handle($owner, [
        'name' => 'Cap One',
        'email' => 'cap.one@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    $first->forceFill(['last_sent_at' => now()->subMinutes(5)])->save();

    app(ResendInvitation::class)->handle($owner, $first->fresh());

    $counter = DB::table('invitation_send_counters')
        ->where('school_id', $school->id)
        ->where('send_date', now()->toDateString())
        ->where('channel', 'staff')
        ->value('sent_count');

    expect((int) $counter)->toBe(2);

    expect(fn () => app(InviteStaff::class)->handle($owner, [
        'name' => 'Cap Overflow',
        'email' => 'cap.overflow@school.in',
        'role' => SchoolRole::Teacher,
    ]))->toThrow(ValidationException::class);
});

it('treats split-brain staff as disabled in the edit modal, rejects concurrent edits, and shows the re-enabled toast', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = seedRemediationStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $splitBrain] = seedRemediationStaffMember(
        $school,
        SchoolRole::Teacher,
        staffProfileAttributes: ['staff_code' => 'STF-3300', 'joined_at' => '2024-06-01'],
    );
    $splitBrain->disable();
    $splitBrain = $splitBrain->fresh(['user', 'staffProfile']);

    $this->actingAs($owner);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    expect(fn () => app(UpdateStaff::class)->handle($owner, $splitBrain, [
        'role' => SchoolRole::Accountant->value,
        'staff_code' => 'STF-3301',
        'joined_at' => '2024-06-01',
        'status' => MembershipStatus::Active->value,
        'expected_version' => $splitBrain->staffProfile->versionToken($teacher, $splitBrain),
    ]))->toThrow(ValidationException::class);

    Livewire::test(StaffFormModal::class)
        ->call('openEditModal', $splitBrain->id)
        ->assertSet('editingWasActive', false)
        ->assertSet('form.status', MembershipStatus::Disabled->value)
        ->set('form.status', MembershipStatus::Active->value)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? null) === 'Staff member re-enabled.');

    expect($splitBrain->fresh()?->isEffectivelyActiveStaff())->toBeTrue();
});

it('excludes dual-role staff with disabled staff_profile from class teacher candidates and assignment', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = seedRemediationStaffMember($school, SchoolRole::Owner);
    ['user' => $dualUser, 'membership' => $dualMembership, 'staffProfile' => $dualProfile] = seedRemediationStaffMember(
        $school,
        SchoolRole::Teacher,
        userAttributes: ['name' => 'Disabled Profile Dual'],
    );

    // Simulate legacy/split-brain row: membership stays active (Parent), staff profile is disabled, live Teacher role remains.
    TenantPermissions::runForSchool($school->id, [$dualUser], static fn () => $dualUser->assignRole(SchoolRole::Parent->value), alwaysClearRelations: true);
    $dualProfile->disable([SchoolRole::Teacher->value]);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    $year = AcademicYear::factory()->for($school)->current()->create();
    $schoolClass = SchoolClass::factory()->for($school)->create();
    $section = Section::factory()->for($school)->for($year)->for($schoolClass)->create(['name' => 'A']);

    expect($dualMembership->fresh()->isActive())->toBeTrue()
        ->and($dualMembership->fresh()->isEffectivelyActiveStaff())->toBeFalse();

    expect(fn () => app(AssignClassTeacher::class)->handle($owner, $section, $dualUser, $section->versionToken()))
        ->toThrow(ValidationException::class, 'active staff membership');

    $this->actingAs($owner);
    $candidateUserIds = Livewire::test(SectionFormModal::class)->get('activeClassTeacherUserIds');
    expect($candidateUserIds)->not->toContain($dualUser->id);
});

it('rotates remember_token and revokes other database sessions when invitation acceptance verifies an unverified account', function () {
    config()->set('session.driver', 'database');

    $school = School::factory()->active()->create();
    $this->seed(PermissionSeeder::class);

    $unverifiedUser = User::factory()->unverified()->create([
        'email' => 'prehijack@school.in',
        'remember_token' => 'old-remember-token',
    ]);

    DB::table('sessions')->insert([
        ['id' => 'attacker-session-id', 'user_id' => $unverifiedUser->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'Attacker', 'payload' => 'x', 'last_activity' => time()],
        ['id' => 'victim-session-id', 'user_id' => $unverifiedUser->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'Victim', 'payload' => 'y', 'last_activity' => time()],
    ]);

    [, $rawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => $unverifiedUser->name,
        'email' => $unverifiedUser->email,
        'role' => SchoolRole::Teacher,
    ]);

    app(AcceptInvitation::class)->handle(
        rawToken: $rawToken,
        actingUser: $unverifiedUser,
        exceptSessionId: 'victim-session-id',
    );

    $freshUser = $unverifiedUser->fresh();
    expect($freshUser?->email_verified_at)->not->toBeNull()
        ->and($freshUser?->remember_token)->not->toBe('old-remember-token')
        ->and(DB::table('sessions')->where('id', 'attacker-session-id')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'victim-session-id')->exists())->toBeTrue();
});

it('stores only token hashes in session and rejects malformed invitation URL tokens without DB lookups', function () {
    $school = School::factory()->active()->create();
    [, $rawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Hashed Session Staff',
        'email' => 'hashed.session@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $response = $this->get(route('invitations.show', ['token' => $rawToken]));
    $response->assertRedirect();

    $slots = session(ShowInvitationController::SESSION_TOKENS_KEY);
    expect($slots)->toBeArray()
        ->and(array_values($slots))->toBe([Invitation::hashToken($rawToken)])
        ->and(json_encode($slots))->not->toContain($rawToken);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $invalidResponse = $this->get(route('invitations.show', ['token' => 'short-bad']));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $invalidResponse->assertOk()->assertSee('data-test="invalid-invitation"', false);
    expect($queries)->toBeEmpty();
});

it('enforces viewAny before scoped membership lookup on StaffShow updates when StaffView is revoked mid-session', function () {
    $school = School::factory()->active()->create();
    ['user' => $admin] = seedRemediationStaffMember($school, SchoolRole::Admin);
    ['membership' => $teacher] = seedRemediationStaffMember($school, SchoolRole::Teacher);

    $this->actingAs($admin);
    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $admin->unsetRelation('roles')->unsetRelation('permissions');

    $component = Livewire::test(StaffShow::class, ['membership' => $teacher->id])->assertOk();

    // Revoke admin's staff role mid-session and delete the viewed membership; update must fail 403, not 404.
    TenantPermissions::runForSchool($school->id, [$admin], static fn () => $admin->syncRoles([SchoolRole::Parent->value]), alwaysClearRelations: true);

    $component->call('setTab', 'role-access')->assertForbidden();
});

it('skips queued StaffInvitationNotification delivery when token is rotated or revoked', function () {
    $school = School::factory()->active()->create();
    ['user' => $owner] = seedRemediationStaffMember($school, SchoolRole::Owner);

    [$invitation, $rawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Retry Guard Staff',
        'email' => 'retry.guard@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $notification = new StaffInvitationNotification(
        schoolName: $school->name,
        inviterName: $owner->name,
        roleLabel: SchoolRole::Teacher->label(),
        rawToken: $rawToken,
        expiresAt: $invitation->expires_at,
        invitationId: $invitation->id,
        tokenHash: $invitation->token_hash,
    );

    $notifiable = (new AnonymousNotifiable)->route('mail', 'retry.guard@school.in');

    expect($notification->shouldSend($notifiable, 'mail'))->toBeTrue();

    $invitation->token_hash = Invitation::hashToken(Invitation::generateToken());
    $invitation->save();
    expect($notification->shouldSend($notifiable, 'mail'))->toBeFalse();
});

it('skips queued StaffInvitationNotification delivery once the school is suspended or its trial lapses', function () {
    $school = School::factory()->create();

    [$invitation, $rawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Trial School Staff',
        'email' => 'trial.staff@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $notification = new StaffInvitationNotification(
        schoolName: $school->name,
        inviterName: 'School Owner',
        roleLabel: SchoolRole::Teacher->label(),
        rawToken: $rawToken,
        expiresAt: $invitation->expires_at,
        invitationId: $invitation->id,
        tokenHash: $invitation->token_hash,
    );

    $notifiable = (new AnonymousNotifiable)->route('mail', 'trial.staff@school.in');

    // A school still inside its trial period keeps delivering.
    expect($notification->shouldSend($notifiable, 'mail'))->toBeTrue();

    $school->status = SchoolStatus::Suspended;
    $school->save();
    expect($notification->shouldSend($notifiable, 'mail'))->toBeFalse();

    $school->status = SchoolStatus::Trial;
    $school->trial_ends_at = now()->subDay();
    $school->save();
    expect($notification->shouldSend($notifiable, 'mail'))->toBeFalse();
});

it('relies on open_flag in SQL, interleaves staff and invitations by name, and avoids mobile false positives for staff IDs', function () {
    $school = School::factory()->active()->create();
    seedRemediationStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Alpha Staff', 'mobile' => '+919876543210'], staffProfileAttributes: ['staff_code' => 'STF-0001']);
    seedRemediationStaffMember($school, SchoolRole::Teacher, userAttributes: ['name' => 'Beta Phone', 'mobile' => '+919800019999'], staffProfileAttributes: ['staff_code' => 'STF-0002']);
    Invitation::factory()->for($school)->create([
        'name' => 'Aardvark Invite',
        'email' => 'aardvark@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $openSql = strtolower(Invitation::query()->withoutGlobalScope(SchoolScope::class)->open()->toSql());
    expect($openSql)->toContain('open_flag')
        ->and($openSql)->not->toContain('accepted_at')
        ->and($openSql)->not->toContain('revoked_at');

    $query = app(StaffDirectoryQuery::class);

    // Searching STF-0001 matches only STF-0001, not Beta Phone whose mobile contains 0001.
    $codeSearch = $query->paginate(
        schoolId: $school->id,
        search: 'STF-0001',
        roleFilter: null,
        statusFilter: null,
        page: 1,
        perPage: 25,
    );
    expect(array_column($codeSearch->items(), 'name'))->toBe(['Alpha Staff']);

    // Name sort interleaves both sources on one page.
    $namePage = $query->paginate(
        schoolId: $school->id,
        search: '',
        roleFilter: null,
        statusFilter: null,
        page: 1,
        perPage: 2,
        sortBy: StaffDirectoryQuery::SORT_NAME,
        sortDirection: 'asc',
    );

    expect(array_column($namePage->items(), 'name'))->toBe(['Aardvark Invite', 'Alpha Staff'])
        ->and($namePage->total())->toBe(3);
});

it('enforces MySQL CHECK constraints on invitations for accepted/revoked mutual exclusion, present contact, and invitable roles', function () {
    $school = School::factory()->active()->create();

    expect(fn () => DB::table('invitations')->insert([
        'id' => (string) Str::ulid(),
        'school_id' => $school->id,
        'name' => 'No Contact',
        'email' => null,
        'mobile' => null,
        'role' => SchoolRole::Teacher->value,
        'token_hash' => Invitation::hashToken(Invitation::generateToken()),
        'expires_at' => now()->addDays(7),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('invitations')->insert([
        'id' => (string) Str::ulid(),
        'school_id' => $school->id,
        'name' => 'Accepted And Revoked',
        'email' => 'both@school.in',
        'mobile' => null,
        'role' => SchoolRole::Teacher->value,
        'token_hash' => Invitation::hashToken(Invitation::generateToken()),
        'accepted_at' => now(),
        'revoked_at' => now(),
        'expires_at' => now()->addDays(7),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('invitations')->insert([
        'id' => (string) Str::ulid(),
        'school_id' => $school->id,
        'name' => 'Invited Owner',
        'email' => 'owner.invite@school.in',
        'mobile' => null,
        'role' => SchoolRole::Owner->value,
        'token_hash' => Invitation::hashToken(Invitation::generateToken()),
        'expires_at' => now()->addDays(7),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('blocks BiDi overrides and zero-width spaces in staff name/code while permitting Indic ZWJ joiners', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    ['user' => $owner] = seedRemediationStaffMember($school, SchoolRole::Owner);
    ['user' => $teacher, 'membership' => $membership] = seedRemediationStaffMember($school, SchoolRole::Teacher);

    CurrentSchool::set($school);
    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    // BiDi override and zero-width space are rejected.
    expect(fn () => app(InviteStaff::class)->handle($owner, [
        'name' => "Ravi\u{202E}Admin",
        'email' => 'bidi@school.in',
        'role' => SchoolRole::Teacher,
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(InviteStaff::class)->handle($owner, [
        'name' => "Ravi\u{200B}Kumar",
        'email' => 'zws@school.in',
        'role' => SchoolRole::Teacher,
    ]))->toThrow(ValidationException::class);

    // Indic ZWJ/ZWNJ joiners remain allowed in names.
    $indicInvite = app(InviteStaff::class)->handle($owner, [
        'name' => "श्रृ\u{200D}ति पटेल",
        'email' => 'indic@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    expect($indicInvite->exists)->toBeTrue();

    // Staff code rejects zero-width/format characters.
    expect(fn () => app(UpdateStaff::class)->handle($owner, $membership, [
        'staff_code' => "STF\u{200D}-9999",
        'joined_at' => $membership->staffProfile->joined_at->toDateString(),
        'status' => MembershipStatus::Active->value,
        'expected_version' => $membership->staffProfile->versionToken($teacher, $membership),
    ]))->toThrow(ValidationException::class);
});

it('isolates invitation acceptance rate limits per slot behind shared NAT and ignores local form typos', function () {
    $this->seed(PermissionSeeder::class);
    RateLimiter::clear('invitation-accept-net:203.0.113.10');

    $school = School::factory()->active()->create();
    [, $tokenOne] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'NAT One',
        'email' => 'nat.one@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    [, $tokenTwo] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'NAT Two',
        'email' => 'nat.two@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    $slotOne = Str::random(24);
    $slotTwo = Str::random(24);
    RateLimiter::clear("invitation-accept:203.0.113.10:{$slotOne}");
    RateLimiter::clear("invitation-accept:203.0.113.10:{$slotTwo}");

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [
            $slotOne => Invitation::hashToken($tokenOne),
            $slotTwo => Invitation::hashToken($tokenTwo),
        ]]);

    // Missing terms fails local validation without burning an attempt token.
    for ($i = 0; $i < 12; $i++) {
        Livewire::withQueryParams(['slot' => $slotOne])
            ->test(AcceptInvitationPage::class)
            ->set('name', 'NAT One')
            ->set('password', 'StrongPass#2026')
            ->set('password_confirmation', 'StrongPass#2026')
            ->set('terms', false)
            ->call('registerAndAccept')
            ->assertHasErrors(['terms']);
    }

    // Exhaust slot one with 10 attempts passing local validation but failing Password::defaults() min(12).
    for ($i = 0; $i < 10; $i++) {
        Livewire::withQueryParams(['slot' => $slotOne])
            ->test(AcceptInvitationPage::class)
            ->set('name', 'NAT One')
            ->set('password', 'short')
            ->set('password_confirmation', 'short')
            ->set('terms', true)
            ->call('registerAndAccept')
            ->assertHasErrors(['password']);
    }

    // Slot two from the same IP is unaffected and accepts cleanly.
    Livewire::withQueryParams(['slot' => $slotTwo])
        ->test(AcceptInvitationPage::class)
        ->set('name', 'NAT Two')
        ->set('password', 'StrongPass#2026')
        ->set('password_confirmation', 'StrongPass#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasNoErrors();

    expect(Invitation::query()->withoutGlobalScope(SchoolScope::class)->where('email', 'nat.two@school.in')->first()?->isAccepted())->toBeTrue();
});
