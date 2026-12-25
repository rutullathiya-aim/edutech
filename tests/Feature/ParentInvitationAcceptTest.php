<?php

use App\Actions\Guardians\InviteGuardianPortal;
use App\Actions\Guardians\UnlinkGuardianAccount;
use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Staff\InviteStaff;
use App\Actions\Staff\UpdateStaff;
use App\Enums\GuardianRelationship;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Exceptions\InvalidInvitationException;
use App\Http\Controllers\ShowInvitationController;
use App\Livewire\Dashboards\Guardian as GuardianDashboard;
use App\Livewire\Invitations\Accept as AcceptInvitationPage;
use App\Models\Activity;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Section;
use App\Models\StaffProfile;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Notifications\ParentInvitationNotification;
use App\Tenant\CurrentSchool;
use Database\Seeders\PermissionSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Livewire\Livewire;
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
 * Create a school owner and a linked guardian invitation ready for claim or recovery tests.
 *
 * @param  array<string, mixed>  $guardianOverrides
 * @return array{school: School, owner: User, student: Student, guardian: Guardian, invitation: Invitation, rawToken: string}
 */
function createPendingParentInvite(
    array $guardianOverrides = [],
    ?School $school = null,
): array {
    Notification::fake();

    $school ??= School::factory()->active()->create(['name' => 'Saraswati Vidyalaya']);
    $owner = User::factory()->create(['name' => 'Aarav Mehta']);
    Membership::factory()->active()->for($school)->for($owner)->create();

    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');
    $owner->assignRole(SchoolRole::Owner->value);
    $owner->unsetRelation('roles')->unsetRelation('permissions');
    setPermissionsTeamId(null);

    CurrentSchool::set($school);

    try {
        $student = Student::factory()->for($school)->create();
        $guardian = Guardian::factory()->for($school)->create([
            'name' => 'Ramesh Patel',
            'email' => null,
            'mobile' => '9876543210',
            ...$guardianOverrides,
        ]);

        StudentGuardian::factory()
            ->for($school)
            ->for($student)
            ->for($guardian)
            ->primary()
            ->create(['relationship' => GuardianRelationship::Father]);

        $result = app(InviteGuardianPortal::class)->handle($owner, $guardian);
    } finally {
        CurrentSchool::forget();
        setPermissionsTeamId(null);
    }

    $invitation = $result['invitation'];
    $rawToken = null;

    if ($result['activation_url'] !== null) {
        $path = parse_url($result['activation_url'], PHP_URL_PATH);
        $rawToken = basename((string) $path);
    } else {
        Notification::assertSentOnDemand(
            ParentInvitationNotification::class,
            function (ParentInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$rawToken, $invitation): bool {
                if (Invitation::hashToken($notification->rawToken) === $invitation->token_hash) {
                    $rawToken = $notification->rawToken;

                    return true;
                }

                return false;
            },
        );
    }

    expect($rawToken)->toBeString()->not->toBe('');

    return [
        'school' => $school,
        'owner' => $owner,
        'student' => $student,
        'guardian' => $guardian,
        'invitation' => $invitation,
        'rawToken' => (string) $rawToken,
    ];
}

it('lets a new mobile-only parent claim an activation link, create a verified mobile-only user without a staff profile, and access schools and dashboard', function () {
    $otherSchool = School::factory()->active()->create();

    ['school' => $school, 'guardian' => $guardian, 'invitation' => $invitation, 'rawToken' => $rawToken] = createPendingParentInvite([
        'name' => 'Ramesh Patel',
        'email' => null,
        'mobile' => '9876543210',
    ]);

    $redirectResponse = $this->get(route('invitations.show', ['token' => $rawToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl)
        ->assertHeader('Referrer-Policy', 'no-referrer');

    $acceptPage = $this->get($acceptUrl);
    $acceptPage->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee('Join Saraswati Vidyalaya as Parent')
        ->assertSee('******3210')
        ->assertSee('Mobile number')
        ->assertDontSee('9876543210')
        ->assertDontSee('+919876543210');

    expect($acceptPage->getContent())->not->toContain($rawToken)
        ->and($acceptPage->getContent())->not->toContain($invitation->token_hash);

    $previousSessionId = session()->getId();

    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->assertSet('name', 'Ramesh Patel')
        ->set('name', 'Ramesh K. Patel')
        ->set('password', 'StrongParent#2026')
        ->set('password_confirmation', 'StrongParent#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    $user = User::where('mobile', '+919876543210')->first();

    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('Ramesh K. Patel')
        ->and($user->email)->toBeNull()
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->mobile)->toBe('+919876543210')
        ->and($user->mobile_verified_at)->not->toBeNull()
        ->and($user->hasVerifiedContact())->toBeTrue();

    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($previousSessionId)
        ->and(session()->has(ShowInvitationController::SESSION_TOKENS_KEY))->toBeFalse();

    $membership = Membership::where('school_id', $school->id)
        ->where('user_id', $user->id)
        ->first();

    expect($membership)->not->toBeNull()
        ->and($membership->status)->toBe(MembershipStatus::Active)
        ->and($membership->staffProfile)->toBeNull()
        ->and($user->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and($user->rolesForSchool($otherSchool->id))->toBe([])
        ->and($guardian->fresh()?->user_id)->toBe($user->id)
        ->and($invitation->fresh()?->accepted_at)->not->toBeNull()
        ->and($invitation->fresh()?->accepted_by)->toBe($user->id)
        ->and($invitation->fresh()?->open_flag)->toBeNull();

    $this->actingAs($user)
        ->get(route('schools.index'))
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSeeLivewire(GuardianDashboard::class);

    $audit = Activity::where('event', 'parent_invitation_accepted')
        ->where('subject_id', $invitation->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->log_name)->toBe('guardian')
        ->and($audit->school_id)->toBe($school->id)
        ->and($audit->causer_id)->toBe($user->id)
        ->and($audit->properties->get('contact'))->toBe('******3210')
        ->and($audit->properties->get('terms_version'))->not->toBeNull()
        ->and($audit->properties->get('terms_accepted_ip'))->toBe('127.0.0.1')
        ->and($audit->properties->get('terms_accepted_user_agent'))->toBeString()->not->toBeEmpty();

    $allAuditsJson = json_encode(
        Activity::where('subject_type', '!=', Guardian::class)->get()->toArray(),
    );
    expect($allAuditsJson)->not->toContain($rawToken)
        ->and($allAuditsJson)->not->toContain($invitation->token_hash)
        ->and($allAuditsJson)->not->toContain('9876543210');
});

it('populates unverified mobile on new email-invited parent when mobile is unused and leaves mobile null when already held by another user', function () {
    // 1. Unused mobile -> copied with mobile_verified_at = null.
    ['school' => $school, 'guardian' => $unusedMobileGuardian, 'rawToken' => $unusedToken] = createPendingParentInvite([
        'name' => 'Kavita Rao',
        'email' => 'kavita.parent@example.com',
        'mobile' => '9876543211',
    ]);

    $redirectResponse = $this->get(route('invitations.show', ['token' => $unusedToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $this->get($acceptUrl)
        ->assertOk()
        ->assertSee('ka***@example.com')
        ->assertDontSee('kavita.parent@example.com')
        ->assertDontSee('9876543211');

    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->set('password', 'StrongParent#2026')
        ->set('password_confirmation', 'StrongParent#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    $kavita = User::where('email', 'kavita.parent@example.com')->first();
    expect($kavita)->not->toBeNull()
        ->and($kavita->email_verified_at)->not->toBeNull()
        ->and($kavita->mobile)->toBe('+919876543211')
        ->and($kavita->mobile_verified_at)->toBeNull()
        ->and($unusedMobileGuardian->fresh()?->user_id)->toBe($kavita->id);

    auth()->logout();
    session()->flush();

    // 2. Shared spouse mobile already held by another User -> keeps users.mobile = null cleanly without crashing.
    $spouseUser = User::factory()->create([
        'name' => 'Suresh Sharma',
        'email' => 'suresh.sharma@example.com',
        'mobile' => '+919876543212',
    ]);

    ['guardian' => $sharedMobileGuardian, 'invitation' => $sharedInvite, 'rawToken' => $sharedToken] = createPendingParentInvite([
        'name' => 'Meena Sharma',
        'email' => 'meena.sharma@example.com',
        'mobile' => '9876543212',
    ], $school);

    $redirectResponse = $this->get(route('invitations.show', ['token' => $sharedToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');

    $redirectResponse->assertRedirect(route('invitations.accept', ['slot' => $slot]));

    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->set('password', 'StrongParent#2026')
        ->set('password_confirmation', 'StrongParent#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    $meena = User::where('email', 'meena.sharma@example.com')->first();
    expect($meena)->not->toBeNull()
        ->and($meena->email_verified_at)->not->toBeNull()
        ->and($meena->mobile)->toBeNull()
        ->and($meena->mobile_verified_at)->toBeNull()
        ->and($spouseUser->fresh()?->mobile)->toBe('+919876543212')
        ->and($sharedMobileGuardian->fresh()?->user_id)->toBe($meena->id)
        ->and($sharedInvite->fresh()?->isAccepted())->toBeTrue();
});

it('handles must_login and existing_logged_in for multi-school mobile parents and adds Parent role cleanly for active Teachers', function () {
    $schoolA = School::factory()->active()->create(['name' => 'School Alpha']);
    $schoolB = School::factory()->active()->create(['name' => 'School Beta']);

    // 1. Existing mobile-only parent active in School A receives invite in School B.
    $parentUser = User::factory()->mobileOnly('+919876543213')->create([
        'name' => 'Priya Nair',
        'password' => Hash::make('KnownParent#2026'),
    ]);
    Membership::factory()->active()->for($schoolA)->for($parentUser)->create();
    setPermissionsTeamId($schoolA->id);
    $parentUser->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    ['guardian' => $guardianB, 'invitation' => $inviteB, 'rawToken' => $tokenB] = createPendingParentInvite([
        'name' => 'Priya Nair',
        'email' => null,
        'mobile' => '9876543213',
    ], $schoolB);

    $redirectResponse = $this->get(route('invitations.show', ['token' => $tokenB]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $this->get($acceptUrl)
        ->assertOk()
        ->assertSee('You already have an account. Log in to accept.')
        ->assertSee('******3213')
        ->assertDontSee('9876543213')
        ->assertDontSee('data-test="accept-create-account-form"', false);

    // Forged registration does not create a second user.
    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->set('name', 'Fake')
        ->set('password', 'AnotherPass#2026')
        ->set('password_confirmation', 'AnotherPass#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasErrors('invitation');

    expect(User::where('mobile', '+919876543213')->count())->toBe(1);

    // Logging in redirects back via url.intended to existing_logged_in.
    $this->post(route('login.store'), [
        'email' => '9876543213',
        'password' => 'KnownParent#2026',
    ])->assertRedirect($acceptUrl);

    $this->get($acceptUrl)
        ->assertOk()
        ->assertSee('Join School Beta as Parent')
        ->assertSee('******3213')
        ->assertSee('Accept invitation');

    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->call('acceptExisting')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $schoolB->id]));

    $membershipB = Membership::where('school_id', $schoolB->id)
        ->where('user_id', $parentUser->id)
        ->first();

    expect($membershipB)->not->toBeNull()
        ->and($membershipB->staffProfile)->toBeNull()
        ->and($parentUser->rolesForSchool($schoolB->id))->toBe([SchoolRole::Parent])
        ->and($parentUser->rolesForSchool($schoolA->id))->toBe([SchoolRole::Parent])
        ->and($guardianB->fresh()?->user_id)->toBe($parentUser->id)
        ->and($inviteB->fresh()?->isAccepted())->toBeTrue();

    // Wrong logged-in user cannot accept.
    $wrongUser = User::factory()->mobileOnly('+919876543299')->create();
    ['guardian' => $wrongTargetGuardian, 'invitation' => $wrongTargetInvite, 'rawToken' => $wrongTargetToken] = createPendingParentInvite([
        'email' => null,
        'mobile' => '9876543214',
    ], $schoolB);

    $redirectResponse = $this->actingAs($wrongUser)
        ->get(route('invitations.show', ['token' => $wrongTargetToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $this->actingAs($wrongUser)
        ->get($acceptUrl)
        ->assertOk()
        ->assertSee('******3214')
        ->assertSee('Log out')
        ->assertDontSee('data-test="accept-invitation-button"', false);

    expect(fn () => app(AcceptInvitation::class)->handle($wrongTargetToken, $wrongUser))
        ->toThrow(ValidationException::class);

    expect($wrongTargetGuardian->fresh()?->user_id)->toBeNull()
        ->and($wrongTargetInvite->fresh()?->isAccepted())->toBeFalse();

    // 2. Active Teacher in School A accepts Parent invitation in School A -> keeps staff_code & Teacher role, adds Parent role.
    $teacherUser = User::factory()->create([
        'name' => 'Anil Verma',
        'email' => 'anil.teacher@school.in',
        'mobile' => '+919876543215',
        'mobile_verified_at' => null,
    ]);
    $teacherMembership = Membership::factory()->active()->for($schoolA)->for($teacherUser)->create();
    StaffProfile::factory()->active()->for($schoolA)->for($teacherMembership)->create([
        'staff_code' => 'STF-0042',
    ]);
    setPermissionsTeamId($schoolA->id);
    $teacherUser->assignRole(SchoolRole::Teacher->value);
    setPermissionsTeamId(null);

    ['guardian' => $teacherGuardian, 'invitation' => $teacherParentInvite, 'rawToken' => $teacherParentToken] = createPendingParentInvite([
        'name' => 'Anil Verma',
        'email' => 'anil.teacher@school.in',
        'mobile' => '9876543215',
    ], $schoolA);

    $result = app(AcceptInvitation::class)->handle($teacherParentToken, $teacherUser);

    expect($result['membership']->id)->toBe($teacherMembership->id)
        ->and($result['membership']->staffProfile?->staff_code)->toBe('STF-0042')
        ->and($teacherUser->fresh()?->rolesForSchool($schoolA->id))->toBe([SchoolRole::Teacher, SchoolRole::Parent])
        ->and($teacherGuardian->fresh()?->user_id)->toBe($teacherUser->id)
        ->and($teacherParentInvite->fresh()?->isAccepted())->toBeTrue();

    // Same User cannot be linked to a second Guardian in the same school.
    ['guardian' => $secondGuardianInA, 'invitation' => $secondInviteInA, 'rawToken' => $secondTokenInA] = createPendingParentInvite([
        'name' => 'Duplicate Link',
        'email' => 'anil.teacher@school.in',
        'mobile' => '9876543215',
    ], $schoolA);

    expect(fn () => app(AcceptInvitation::class)->handle($secondTokenInA, $teacherUser))
        ->toThrow(ValidationException::class);

    expect($secondGuardianInA->fresh()?->user_id)->toBeNull()
        ->and($secondInviteInA->fresh()?->isAccepted())->toBeFalse();
});

it('displays only the masked email and never the guardian mobile on email-channel must_login, existing_logged_in, and wrong_user screens', function () {
    $school = School::factory()->active()->create(['name' => 'Vidya Niketan']);

    $invitedUser = User::factory()->create([
        'name' => 'Neha Kulkarni',
        'email' => 'neha.kulkarni@example.com',
        'mobile' => null,
    ]);

    $spouseUser = User::factory()->create([
        'name' => 'Rajesh Kulkarni',
        'email' => 'rajesh.kulkarni@example.com',
        'mobile' => '+919876543280',
    ]);

    ['invitation' => $invitation, 'rawToken' => $rawToken] = createPendingParentInvite([
        'name' => 'Neha Kulkarni',
        'email' => 'neha.kulkarni@example.com',
        'mobile' => '9876543280',
    ], $school);

    expect($invitation->email)->toBe('neha.kulkarni@example.com')
        ->and($invitation->mobile)->toBe('+919876543280');

    // Guest sees must_login with masked email only.
    $redirectResponse = $this->get(route('invitations.show', ['token' => $rawToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $this->get($acceptUrl)
        ->assertOk()
        ->assertSee('data-test="accept-must-login"', false)
        ->assertSee('ne***@example.com')
        ->assertDontSee('******3280')
        ->assertDontSee('9876543280')
        ->assertDontSee('neha.kulkarni@example.com');

    // Spouse sharing the guardian mobile sees wrong_user with masked email only (no misleading mobile).
    $this->actingAs($spouseUser)
        ->get($acceptUrl)
        ->assertOk()
        ->assertSee('data-test="accept-wrong-user"', false)
        ->assertSee('ne***@example.com')
        ->assertDontSee('******3280')
        ->assertDontSee('9876543280');

    // Invited user sees existing_logged_in with masked email only.
    $this->actingAs($invitedUser)
        ->get($acceptUrl)
        ->assertOk()
        ->assertSee('data-test="accept-existing-user"', false)
        ->assertSee('ne***@example.com')
        ->assertDontSee('******3280')
        ->assertDontSee('9876543280');
});

it('reactivates disabled parent-only memberships, grants Parent access to disabled former staff without restoring staff access, and rejects orphaned or deleted guardians', function () {
    $school = School::factory()->active()->create();

    // 1. Disabled parent-only membership reactivates cleanly.
    $disabledParentUser = User::factory()->mobileOnly('+919876543220')->create();
    $disabledParentMembership = Membership::factory()->disabled()->for($school)->for($disabledParentUser)->create();

    ['guardian' => $reactivateGuardian, 'invitation' => $reactivateInvite, 'rawToken' => $reactivateToken] = createPendingParentInvite([
        'email' => null,
        'mobile' => '9876543220',
    ], $school);

    $reactivatedResult = app(AcceptInvitation::class)->handle($reactivateToken, $disabledParentUser);

    expect($reactivatedResult['membership']->id)->toBe($disabledParentMembership->id)
        ->and($reactivatedResult['membership']->isActive())->toBeTrue()
        ->and($reactivatedResult['membership']->disabled_at)->toBeNull()
        ->and($reactivatedResult['membership']->staffProfile)->toBeNull()
        ->and($disabledParentUser->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and($reactivateGuardian->fresh()?->user_id)->toBe($disabledParentUser->id)
        ->and($reactivateInvite->fresh()?->isAccepted())->toBeTrue();

    // 2a. Disabled former staff membership (disabled staff_profile) activates membership with Parent only and keeps staff_profile disabled without creating a duplicate row.
    $disabledStaffUser = User::factory()->mobileOnly('+919876543221')->create();
    $disabledStaffMembership = Membership::factory()->disabled()->for($school)->for($disabledStaffUser)->create();
    $disabledStaffProfile = StaffProfile::factory()->disabled([SchoolRole::Teacher->value])->for($school)->for($disabledStaffMembership)->create([
        'staff_code' => 'STF-0009',
    ]);

    ['guardian' => $staffParentGuardian, 'invitation' => $staffParentInvite, 'rawToken' => $staffParentToken] = createPendingParentInvite([
        'email' => null,
        'mobile' => '9876543221',
    ], $school);

    $staffParentResult = app(AcceptInvitation::class)->handle($staffParentToken, $disabledStaffUser);

    expect($staffParentResult['membership']->id)->toBe($disabledStaffMembership->id)
        ->and($staffParentResult['membership']->isActive())->toBeTrue()
        ->and($staffParentResult['membership']->disabled_at)->toBeNull()
        ->and($disabledStaffUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and($disabledStaffUser->fresh()?->staffRoleForSchool($school->id))->toBeNull()
        ->and($disabledStaffProfile->fresh()?->isDisabled())->toBeTrue()
        ->and($disabledStaffProfile->fresh()?->staff_code)->toBe('STF-0009')
        ->and($disabledStaffProfile->fresh()?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and(StaffProfile::query()->withoutGlobalScope(SchoolScope::class)->where('membership_id', $disabledStaffMembership->id)->count())->toBe(1)
        ->and($staffParentGuardian->fresh()?->user_id)->toBe($disabledStaffUser->id)
        ->and($staffParentInvite->fresh()?->isAccepted())->toBeTrue();

    // 2b. Disabled former staff with no staff_profile but linked records activates membership with Parent only and creates no staff_profile row.
    $linkedDataUser = User::factory()->mobileOnly('+919876543222')->create();
    $linkedDataMembership = Membership::factory()->disabled()->for($school)->for($linkedDataUser)->create();
    Section::factory()->for($school)->create([
        'class_teacher_user_id' => $linkedDataUser->id,
    ]);

    ['guardian' => $linkedDataGuardian, 'invitation' => $linkedDataInvite, 'rawToken' => $linkedDataToken] = createPendingParentInvite([
        'email' => null,
        'mobile' => '9876543222',
    ], $school);

    $linkedDataResult = app(AcceptInvitation::class)->handle($linkedDataToken, $linkedDataUser);

    expect($linkedDataResult['membership']->id)->toBe($linkedDataMembership->id)
        ->and($linkedDataResult['membership']->isActive())->toBeTrue()
        ->and($linkedDataUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and(StaffProfile::query()->withoutGlobalScope(SchoolScope::class)->where('membership_id', $linkedDataMembership->id)->count())->toBe(0)
        ->and($linkedDataGuardian->fresh()?->user_id)->toBe($linkedDataUser->id)
        ->and($linkedDataInvite->fresh()?->isAccepted())->toBeTrue();

    // 3. Orphaned guardian (student link deleted before claim) rejects with InvalidInvitationException and invalid screen.
    ['guardian' => $orphanGuardian, 'invitation' => $orphanInvite, 'rawToken' => $orphanToken] = createPendingParentInvite([
        'email' => null,
        'mobile' => '9876543223',
    ], $school);

    StudentGuardian::withoutGlobalScope(SchoolScope::class)
        ->where('school_id', $school->id)
        ->where('guardian_id', $orphanGuardian->id)
        ->delete();

    expect(fn () => app(AcceptInvitation::class)->handle($orphanToken, null, [
        'name' => 'Orphan Parent',
        'password' => 'StrongParent#2026',
    ]))->toThrow(InvalidInvitationException::class);

    $orphanSlot = 'orphanslot1234567890abc';
    $this->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$orphanSlot => Invitation::hashToken($orphanToken)]])
        ->get(route('invitations.accept', ['slot' => $orphanSlot]))
        ->assertOk()
        ->assertSee('data-test="invalid-invitation"', false);

    // 4. Deleted guardian (guardian_id nulled after detaching student links) rejects with InvalidInvitationException.
    ['guardian' => $deletedGuardian, 'invitation' => $deletedGuardianInvite, 'rawToken' => $deletedGuardianToken] = createPendingParentInvite([
        'email' => null,
        'mobile' => '9876543224',
    ], $school);

    StudentGuardian::withoutGlobalScope(SchoolScope::class)
        ->where('school_id', $school->id)
        ->where('guardian_id', $deletedGuardian->id)
        ->delete();
    $deletedGuardian->delete();
    expect($deletedGuardianInvite->fresh()?->guardian_id)->toBeNull();

    expect(fn () => app(AcceptInvitation::class)->handle($deletedGuardianToken, null, [
        'name' => 'Deleted Guardian',
        'password' => 'StrongParent#2026',
    ]))->toThrow(InvalidInvitationException::class);
});

it('supports mobile-only password recovery with exact mobile verification, session/remember rotation, and 2FA-safe login redirect', function () {
    config(['session.driver' => 'database']);
    Notification::fake();

    $school = School::factory()->active()->create(['name' => 'Nalanda Public School']);
    $owner = User::factory()->create(['name' => 'Owner']);
    Membership::factory()->active()->for($school)->for($owner)->create();
    setPermissionsTeamId($school->id);
    $owner->assignRole(SchoolRole::Owner->value);
    setPermissionsTeamId(null);

    $user = User::factory()
        ->mobileOnly('+919876543230')
        ->withTwoFactor()
        ->create([
            'name' => 'Sunita Devi',
            'password' => Hash::make('OldParentPass#2026'),
            'mobile_verified_at' => null,
            'remember_token' => 'old-remember-token-value',
        ]);

    Membership::factory()->active()->for($school)->for($user)->create();
    setPermissionsTeamId($school->id);
    $user->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    // Seed existing database sessions for this user to verify invalidation across devices.
    DB::table('sessions')->insert([
        [
            'id' => Str::random(40),
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'TestBrowser/1.0',
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ],
    ]);

    CurrentSchool::set($school);

    $student = Student::factory()->for($school)->create();
    $guardian = Guardian::factory()->for($school)->create([
        'user_id' => $user->id,
        'name' => 'Sunita Devi',
        'email' => null,
        'mobile' => '9876543230',
    ]);
    StudentGuardian::factory()->for($school)->for($student)->for($guardian)->primary()->create();

    $recovery = app(InviteGuardianPortal::class)->handle($owner, $guardian);
    CurrentSchool::forget();

    $rawToken = basename((string) parse_url((string) $recovery['activation_url'], PHP_URL_PATH));
    $recoveryInvitation = $recovery['invitation'];

    $redirectResponse = $this->get(route('invitations.show', ['token' => $rawToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $page = $this->get($acceptUrl);
    $page->assertOk()
        ->assertSee('data-test="accept-mobile-recovery-form"', false)
        ->assertSee('******3230')
        ->assertDontSee('9876543230')
        ->assertDontSee('+919876543230');

    // Rejects masked mobile string and mismatched mobile number.
    foreach (['******3230', '9876543299', '12345'] as $badMobile) {
        Livewire::withQueryParams(['slot' => $slot])
            ->test(AcceptInvitationPage::class)
            ->set('confirm_mobile', $badMobile)
            ->set('password', 'NewParentPass#2026')
            ->set('password_confirmation', 'NewParentPass#2026')
            ->call('resetPasswordWithRecovery')
            ->assertHasErrors('confirm_mobile');
    }

    expect(Hash::check('OldParentPass#2026', (string) $user->fresh()?->password))->toBeTrue()
        ->and($recoveryInvitation->fresh()?->isPending())->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(1);

    // Direct call without recoveryInput also rejects.
    expect(fn () => app(AcceptInvitation::class)->handle($rawToken))
        ->toThrow(ValidationException::class);

    // Valid full mobile (in local 10-digit format) while an existing session is authenticated resets password,
    // rotates remember_token, deletes DB sessions, logs out, invalidates session, and redirects to login without bypassing 2FA.
    $this->actingAs($user);
    $sessionIdBeforeRecovery = session()->getId();

    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->set('confirm_mobile', '9876543230')
        ->set('password', 'NewParentPass#2026')
        ->set('password_confirmation', 'NewParentPass#2026')
        ->call('resetPasswordWithRecovery')
        ->assertHasNoErrors()
        ->assertRedirect(route('login'))
        ->assertSessionHas('status');

    $this->assertGuest();
    expect(session()->getId())->not->toBe($sessionIdBeforeRecovery);

    $refreshedUser = $user->fresh();
    expect($refreshedUser)->not->toBeNull()
        ->and(Hash::check('NewParentPass#2026', (string) $refreshedUser->password))->toBeTrue()
        ->and(Hash::check('OldParentPass#2026', (string) $refreshedUser->password))->toBeFalse()
        ->and($refreshedUser->mobile_verified_at)->not->toBeNull()
        ->and($refreshedUser->remember_token)->not->toBe('old-remember-token-value')
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and($recoveryInvitation->fresh()?->isAccepted())->toBeTrue()
        ->and($recoveryInvitation->fresh()?->accepted_by)->toBe($user->id)
        ->and(session()->has(ShowInvitationController::SESSION_TOKENS_KEY))->toBeFalse();

    $audit = Activity::where('event', 'parent_password_reset_via_link')
        ->where('subject_id', $recoveryInvitation->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->causer_id)->toBe($user->id)
        ->and($audit->school_id)->toBe($school->id);

    // Direct call with formatted mobile key succeeds too, and logs out any active session via Livewire.
    $allAuditsJson = json_encode(
        Activity::where('subject_type', '!=', Guardian::class)->get()->toArray(),
    );
    expect($allAuditsJson)->not->toContain($rawToken)
        ->and($allAuditsJson)->not->toContain($recoveryInvitation->token_hash)
        ->and($allAuditsJson)->not->toContain('9876543230');

    // Logging in with the new password MUST still challenge 2FA rather than bypassing it.
    if (Features::canManageTwoFactorAuthentication()) {
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $this->post(route('login.store'), [
            'email' => '9876543230',
            'password' => 'NewParentPass#2026',
        ])->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
    }
});

it('rejects mobile-only recovery if account becomes multi-school or gains email, allows recovery for disabled former staff, and throttles recovery attempts', function () {
    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();

    $user = User::factory()->mobileOnly('+919876543240')->create([
        'password' => Hash::make('OldParentPass#2026'),
    ]);
    $membershipA = Membership::factory()->active()->for($schoolA)->for($user)->create();
    setPermissionsTeamId($schoolA->id);
    $user->assignRole(SchoolRole::Parent->value);
    setPermissionsTeamId(null);

    CurrentSchool::set($schoolA);
    $student = Student::factory()->for($schoolA)->create();
    $guardian = Guardian::factory()->for($schoolA)->create([
        'user_id' => $user->id,
        'email' => null,
        'mobile' => '+919876543240',
    ]);
    StudentGuardian::factory()->for($schoolA)->for($student)->for($guardian)->primary()->create();
    CurrentSchool::forget();

    [$recoveryInvite, $rawToken] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $guardian->id,
        'name' => $guardian->name,
        'email' => null,
        'mobile' => $user->mobile,
        'role' => SchoolRole::Parent,
    ]);

    // 1. User joins a second active school -> blocked cleanly.
    $membershipB = Membership::factory()->active()->for($schoolB)->for($user)->create();

    expect(fn () => app(AcceptInvitation::class)->handle($rawToken, null, null, [
        'mobile' => '9876543240',
        'password' => 'NewParentPass#2026',
    ]))->toThrow(ValidationException::class);

    $recoverySlot = 'recoveryslot1234567890ab';
    $this->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$recoverySlot => Invitation::hashToken($rawToken)]])
        ->get(route('invitations.accept', ['slot' => $recoverySlot]))
        ->assertOk()
        ->assertSee('data-test="invalid-invitation"', false);

    $membershipB->disable();

    // 2. User gains an email address -> blocked cleanly.
    $user->forceFill(['email' => 'now.has.email@example.com'])->save();

    expect(fn () => app(AcceptInvitation::class)->handle($rawToken, null, null, [
        'mobile' => '9876543240',
        'password' => 'NewParentPass#2026',
    ]))->toThrow(ValidationException::class);

    $user->forceFill(['email' => null])->save();

    // 3. Rate limit on Invitations\Accept::resetPasswordWithRecovery (10 attempts per minute).
    $this->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$recoverySlot => Invitation::hashToken($rawToken)]]);

    for ($attempt = 1; $attempt <= 10; $attempt++) {
        Livewire::withQueryParams(['slot' => $recoverySlot])
            ->test(AcceptInvitationPage::class)
            ->set('confirm_mobile', '9876543299')
            ->set('password', 'NewParentPass#2026')
            ->set('password_confirmation', 'NewParentPass#2026')
            ->call('resetPasswordWithRecovery')
            ->assertHasErrors('confirm_mobile');
    }

    Livewire::withQueryParams(['slot' => $recoverySlot])
        ->test(AcceptInvitationPage::class)
        ->set('confirm_mobile', '9876543240')
        ->set('password', 'NewParentPass#2026')
        ->set('password_confirmation', 'NewParentPass#2026')
        ->call('resetPasswordWithRecovery')
        ->assertHasErrors('invitation');

    // 4. Disabled former staff profile -> single-school mobile recovery succeeds, activates membership with Parent only, leaves staff_profile disabled with no duplicate row.
    $staffProfile = StaffProfile::factory()->disabled([SchoolRole::Teacher->value])->for($schoolA)->for($membershipA)->create([
        'staff_code' => 'STF-0001',
    ]);
    $membershipA->disable();

    $directResult = app(AcceptInvitation::class)->handle($rawToken, null, null, [
        'mobile' => '+91 98765 43240',
        'password' => 'DirectMobilePass#2026',
    ]);

    expect($directResult['invitation']->fresh()?->isAccepted())->toBeTrue()
        ->and($directResult['membership']->isActive())->toBeTrue()
        ->and($user->fresh()?->rolesForSchool($schoolA->id))->toBe([SchoolRole::Parent])
        ->and($user->fresh()?->staffRoleForSchool($schoolA->id))->toBeNull()
        ->and($staffProfile->fresh()?->isDisabled())->toBeTrue()
        ->and($staffProfile->fresh()?->staff_code)->toBe('STF-0001')
        ->and($staffProfile->fresh()?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and(StaffProfile::query()->withoutGlobalScope(SchoolScope::class)->where('membership_id', $membershipA->id)->count())->toBe(1)
        ->and(Hash::check('DirectMobilePass#2026', (string) $user->fresh()?->password))->toBeTrue();
});

it('disables dual-role staff fail-closed, preserves disabled staff profile on guardian unlink, allows Parent re-invite without restoring staff access, and re-enables cleanly with preserved staff_code', function () {
    Notification::fake();

    $school = School::factory()->active()->create();
    $owner = User::factory()->create(['name' => 'School Owner']);
    $ownerMembership = Membership::factory()->active()->for($school)->for($owner)->create();
    StaffProfile::factory()->active()->for($school)->for($ownerMembership)->create(['staff_code' => 'STF-0001']);

    $dualUser = User::factory()->create([
        'name' => 'Kavita Former Staff',
        'email' => 'kavita.former@school.in',
        'mobile' => '+919876543250',
    ]);
    $dualMembership = Membership::factory()->active()->for($school)->for($dualUser)->create();
    $dualProfile = StaffProfile::factory()->active()->for($school)->for($dualMembership)->create([
        'staff_code' => 'STF-0077',
    ]);

    setPermissionsTeamId($school->id);
    $owner->assignRole(SchoolRole::Owner->value);
    $dualUser->assignRole([SchoolRole::Teacher->value, SchoolRole::Parent->value]);
    setPermissionsTeamId(null);

    CurrentSchool::set($school);

    $student = Student::factory()->for($school)->create();
    $guardian = Guardian::factory()->for($school)->create([
        'user_id' => $dualUser->id,
        'name' => 'Kavita Former Staff',
        'email' => 'kavita.former@school.in',
        'mobile' => '9876543250',
    ]);
    StudentGuardian::factory()->for($school)->for($student)->for($guardian)->primary()->create();

    // 1. Disable staff profile: keeps membership Active and Parent role live, removes Teacher role and snapshots it.
    setPermissionsTeamId($school->id);
    app(UpdateStaff::class)->handle($owner, $dualMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Disabled->value,
        'expected_version' => $dualProfile->versionToken($dualUser, $dualMembership),
    ]);

    expect($dualMembership->fresh()?->isActive())->toBeTrue()
        ->and($dualProfile->fresh()?->isDisabled())->toBeTrue()
        ->and($dualProfile->fresh()?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($dualUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent]);

    // 2. Unlink guardian account: zero live roles remain so membership becomes Disabled while staff_profile stays intact.
    app(UnlinkGuardianAccount::class)->handle($owner, $guardian);

    $dualMembership->refresh();
    $dualProfile->refresh();
    $guardian->refresh();
    $dualUser->unsetRelation('roles')->unsetRelation('permissions');

    expect($dualMembership->isDisabled())->toBeTrue()
        ->and($dualProfile->isDisabled())->toBeTrue()
        ->and($dualProfile->staff_code)->toBe('STF-0077')
        ->and($dualProfile->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and($dualUser->rolesForSchool($school->id))->toBe([])
        ->and($guardian->user_id)->toBeNull();

    // 3. Re-inviting as Parent activates membership with Parent only and keeps staff_profile disabled without duplicating it.
    $parentInviteResult = app(InviteGuardianPortal::class)->handle($owner, $guardian);
    $parentRawToken = null;
    Notification::assertSentOnDemand(
        ParentInvitationNotification::class,
        function (ParentInvitationNotification $notification) use (&$parentRawToken, $parentInviteResult): bool {
            if (Invitation::hashToken($notification->rawToken) === $parentInviteResult['invitation']->token_hash) {
                $parentRawToken = $notification->rawToken;

                return true;
            }

            return false;
        },
    );

    expect($parentRawToken)->toBeString();
    $parentAccepted = app(AcceptInvitation::class)->handle((string) $parentRawToken, $dualUser);

    expect($parentAccepted['membership']->id)->toBe($dualMembership->id)
        ->and($parentAccepted['membership']->isActive())->toBeTrue()
        ->and($dualUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Parent])
        ->and($dualUser->fresh()?->staffRoleForSchool($school->id))->toBeNull()
        ->and($dualProfile->fresh()?->isDisabled())->toBeTrue()
        ->and($dualProfile->fresh()?->staff_code)->toBe('STF-0077')
        ->and($dualProfile->fresh()?->disabled_roles)->toBe([SchoolRole::Teacher->value])
        ->and(StaffProfile::query()->where('membership_id', $dualMembership->id)->count())->toBe(1)
        ->and($parentInviteResult['invitation']->fresh()?->isAccepted())->toBeTrue();

    // 4. Staff re-invite is blocked because a disabled staff_profile exists; Owner re-enables cleanly instead.
    try {
        app(InviteStaff::class)->handle($owner, [
            'name' => 'Kavita Former Staff',
            'email' => 'kavita.former@school.in',
            'role' => SchoolRole::Teacher,
        ]);
        test()->fail('Expected ValidationException for disabled staff profile.');
    } catch (ValidationException $e) {
        expect($e->errors()['email'])->toContain('This person was disabled. Re-enable them instead.');
    }

    $dualMembership->refresh();
    $dualProfile->refresh();

    app(UpdateStaff::class)->handle($owner, $dualMembership, [
        'role' => SchoolRole::Teacher->value,
        'status' => MembershipStatus::Active->value,
        'expected_version' => $dualProfile->versionToken($dualUser, $dualMembership),
    ]);

    $dualProfile->refresh();

    expect($dualMembership->fresh()?->isActive())->toBeTrue()
        ->and($dualProfile->isActive())->toBeTrue()
        ->and($dualProfile->disabled_roles)->toBeNull()
        ->and($dualProfile->disabled_at)->toBeNull()
        ->and($dualProfile->staff_code)->toBe('STF-0077')
        ->and($dualUser->fresh()?->rolesForSchool($school->id))->toBe([SchoolRole::Teacher, SchoolRole::Parent])
        ->and(StaffProfile::query()->where('membership_id', $dualMembership->id)->count())->toBe(1);
});
