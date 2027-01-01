<?php

use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Invitations\AcceptStaffInvitation;
use App\Actions\Staff\InviteStaff;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Exceptions\InvalidInvitationException;
use App\Http\Controllers\ShowInvitationController;
use App\Http\Middleware\EnsureSessionVersionIsCurrent;
use App\Livewire\Invitations\Accept as AcceptInvitationPage;
use App\Models\Activity;
use App\Models\Guardian;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\StaffProfile;
use App\Models\User;
use App\Notifications\StaffInvitationNotification;
use App\Tenant\CurrentSchool;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Create an active school + owner + queued invite and return the invitation and raw token.
 *
 * @return array{school: School, owner: User, invitation: Invitation, rawToken: string}
 */
function createPendingStaffInvite(
    string $email = 'meera.joshi@gmail.com',
    string $name = 'Meera Joshi',
    SchoolRole $role = SchoolRole::Teacher,
    ?School $school = null,
    ?string $joinedAt = null,
): array {
    test()->seed(PermissionSeeder::class);
    Notification::fake();

    $school ??= School::factory()->active()->create(['name' => 'Nalanda Public School']);
    $owner = User::factory()->create(['name' => 'Aarav Mehta']);
    Membership::factory()->active()->for($school)->for($owner)->create();

    setPermissionsTeamId($school->id);
    $owner->unsetRelation('roles')->unsetRelation('permissions');
    $owner->assignRole(SchoolRole::Owner->value);
    $owner->unsetRelation('roles')->unsetRelation('permissions');

    CurrentSchool::set($school);

    try {
        $invitation = app(InviteStaff::class)->handle($owner, [
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'joined_at' => $joinedAt,
        ]);
    } finally {
        CurrentSchool::forget();
        setPermissionsTeamId(null);
    }

    $rawToken = null;
    Notification::assertSentOnDemand(
        StaffInvitationNotification::class,
        function (StaffInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$rawToken, $invitation): bool {
            if (Invitation::hashToken($notification->rawToken) === $invitation->token_hash) {
                $rawToken = $notification->rawToken;

                return true;
            }

            return false;
        },
    );

    expect($rawToken)->toBeString();

    return [
        'school' => $school,
        'owner' => $owner,
        'invitation' => $invitation,
        'rawToken' => (string) $rawToken,
    ];
}

it('handles Case A: creates a verified user using the invitation email only, grants role in that school only, logs in, and regenerates session', function () {
    $otherSchool = School::factory()->active()->create();
    ['school' => $school, 'invitation' => $invitation, 'rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'ravi.sharma@gmail.com',
        name: 'Ravi Sharma',
        role: SchoolRole::Teacher,
    );

    $tokenResponse = $this->get(route('invitations.show', ['token' => $rawToken]));
    $redirectLocation = (string) $tokenResponse->headers->get('Location');
    parse_str((string) parse_url($redirectLocation, PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');

    expect($slot)->not->toBe('');
    $tokenResponse->assertRedirect(route('invitations.accept', ['slot' => $slot]))
        ->assertHeader('Referrer-Policy', 'no-referrer');

    $acceptPage = $this->get($redirectLocation);
    $acceptPage->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee('Join Nalanda Public School as Teacher')
        ->assertSee('At least 12 characters.')
        ->assertSee('ra***@gmail.com')
        ->assertDontSee('ravi.sharma@gmail.com');

    // Neither raw token nor token hash leaks into the rendered page / Livewire snapshot.
    expect($acceptPage->getContent())->not->toContain($rawToken)
        ->and($acceptPage->getContent())->not->toContain($invitation->token_hash);

    $previousSessionId = session()->getId();

    $component = Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->assertSet('name', 'Ravi Sharma')
        ->set('name', 'Ravi K. Sharma')
        ->set('password', 'StrongPass#2026')
        ->set('password_confirmation', 'StrongPass#2026')
        ->set('terms', true);

    // Simulate tampered snapshot/payload attempting to override email via Livewire update.
    expect(fn () => $component->set('email', 'attacker@evil.com'))
        ->not->toThrow(Throwable::class);

    $component->call('registerAndAccept')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    expect(User::where('email', 'attacker@evil.com')->exists())->toBeFalse();

    $newUser = User::where('email', 'ravi.sharma@gmail.com')->first();
    expect($newUser)->not->toBeNull()
        ->and($newUser->name)->toBe('Ravi K. Sharma')
        ->and($newUser->email_verified_at)->not->toBeNull();

    $this->assertAuthenticatedAs($newUser);
    expect(session()->getId())->not->toBe($previousSessionId)
        ->and(session()->has(ShowInvitationController::SESSION_TOKENS_KEY))->toBeFalse();

    $membership = Membership::where('school_id', $school->id)
        ->where('user_id', $newUser->id)
        ->first();

    expect($membership)->not->toBeNull()
        ->and($membership->status)->toBe(MembershipStatus::Active)
        ->and($newUser->staffRoleForSchool($school->id))->toBe(SchoolRole::Teacher)
        ->and($newUser->staffRoleForSchool($otherSchool->id))->toBeNull();

    expect($invitation->fresh()->accepted_at)->not->toBeNull()
        ->and($invitation->fresh()->accepted_by)->toBe($newUser->id)
        ->and($invitation->fresh()->open_flag)->toBeNull();

    $audit = Activity::where('event', 'invitation_accepted')
        ->where('subject_id', $invitation->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->school_id)->toBe($school->id)
        ->and($audit->causer_id)->toBe($newUser->id)
        ->and($audit->properties->get('terms_version'))->not->toBeNull()
        ->and($audit->properties->get('terms_accepted_at'))->not->toBeNull()
        ->and($audit->properties->get('terms_accepted_ip'))->toBe('127.0.0.1')
        ->and($audit->properties->get('terms_accepted_user_agent'))->toBeString()->not->toBeEmpty()
        ->and($audit->properties->get('email'))->toBe('ra***@gmail.com');

    $allAuditsJson = json_encode(Activity::all()->toArray());
    expect($allAuditsJson)->not->toContain($rawToken)
        ->and($allAuditsJson)->not->toContain($invitation->token_hash);
});

it('handles Case B: forces guests with an existing account to log in and redirects back to accept without creating a second account', function () {
    $existingUser = User::factory()->create([
        'name' => 'Existing Teacher',
        'email' => 'existing.teacher@gmail.com',
        'password' => 'KnownPass#2026',
    ]);

    ['school' => $school, 'invitation' => $invitation, 'rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'existing.teacher@gmail.com',
        name: 'Different Draft Name',
        role: SchoolRole::Accountant,
    );

    $redirectResponse = $this->get(route('invitations.show', ['token' => $rawToken]));
    $redirectLocation = (string) $redirectResponse->headers->get('Location');
    parse_str((string) parse_url($redirectLocation, PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $this->get($acceptUrl)
        ->assertOk()
        ->assertSee('You already have an account. Log in to accept.')
        ->assertSee('ex***@gmail.com')
        ->assertSee(route('login'), false)
        ->assertDontSee('data-test="accept-create-account-form"', false);

    // Forged call to registerAndAccept creates no second user and no membership.
    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->set('name', 'Fake')
        ->set('password', 'AnotherPass#123')
        ->set('password_confirmation', 'AnotherPass#123')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasErrors('invitation');

    expect(User::where('email', 'existing.teacher@gmail.com')->count())->toBe(1)
        ->and(Membership::where('school_id', $school->id)->where('user_id', $existingUser->id)->exists())->toBeFalse();

    // Logging in redirects cleanly via url.intended back to /invitations/accept?slot=... as Case C.
    $this->post(route('login.store'), [
        'email' => 'existing.teacher@gmail.com',
        'password' => 'KnownPass#2026',
    ])->assertRedirect($acceptUrl);

    $this->get($acceptUrl)
        ->assertOk()
        ->assertSee('Join Nalanda Public School as Accountant')
        ->assertSee('Accept invitation');

    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->call('acceptExisting')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    expect(User::where('email', 'existing.teacher@gmail.com')->count())->toBe(1)
        ->and($existingUser->staffRoleForSchool($school->id))->toBe(SchoolRole::Accountant)
        ->and($invitation->fresh()->accepted_by)->toBe($existingUser->id);
});

it('signs out the account\'s other sessions when acceptance verifies its email, keeping the accepting session signed in', function () {
    $unverifiedUser = User::factory()->unverified()->create(['email' => 'unverified.teacher@gmail.com']);

    ['school' => $school, 'rawToken' => $rawToken] = createPendingStaffInvite(email: 'unverified.teacher@gmail.com');

    $redirectLocation = (string) $this->actingAs($unverifiedUser)
        ->get(route('invitations.show', ['token' => $rawToken]))
        ->headers->get('Location');
    parse_str((string) parse_url($redirectLocation, PHP_URL_QUERY), $redirectQuery);

    expect(session(EnsureSessionVersionIsCurrent::SESSION_KEY))->toBe(0);

    Livewire::withQueryParams(['slot' => (string) ($redirectQuery['slot'] ?? '')])
        ->test(AcceptInvitationPage::class)
        ->call('acceptExisting')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    expect($unverifiedUser->fresh()?->session_version)->toBe(1)
        ->and(session(EnsureSessionVersionIsCurrent::SESSION_KEY))->toBe(1);

    // A real next request loads the user afresh; the accepting session must still be signed in.
    $unverifiedUser->refresh();

    $this->get(route('dashboard', ['school' => $school->id]))->assertOk();
    $this->assertAuthenticatedAs($unverifiedUser);
});

it('handles Case D: refuses acceptance when logged in with a different email and leaves memberships and roles unchanged', function () {
    $wrongUser = User::factory()->create(['email' => 'wrong.person@gmail.com']);

    ['school' => $school, 'invitation' => $invitation, 'rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'ravi@gmail.com',
        role: SchoolRole::Teacher,
    );

    $redirectResponse = $this->actingAs($wrongUser)
        ->get(route('invitations.show', ['token' => $rawToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $this->actingAs($wrongUser)
        ->get($acceptUrl)
        ->assertOk()
        ->assertSee('This invitation was sent to ra***@gmail.com. Log out, sign in with that account, then open the invitation link again.')
        ->assertSee('Log out')
        ->assertDontSee('data-test="accept-invitation-button"', false)
        ->assertDontSee('data-test="accept-create-account-form"', false);

    Livewire::actingAs($wrongUser)
        ->withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->call('acceptExisting')
        ->assertHasErrors('invitation');

    expect(fn () => app(AcceptInvitation::class)->handle($rawToken, $wrongUser))
        ->toThrow(ValidationException::class);

    expect(Membership::where('school_id', $school->id)->where('user_id', $wrongUser->id)->exists())->toBeFalse()
        ->and($wrongUser->staffRoleForSchool($school->id))->toBeNull()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('shows the same generic invalid page for expired, revoked, accepted, and wrong tokens, and GET never accepts', function () {
    $school = School::factory()->active()->create();
    $this->seed(PermissionSeeder::class);

    // Expired
    [$expiredInvite, $expiredToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Expired',
        'email' => 'expired@school.in',
        'role' => SchoolRole::Teacher,
        'expires_at' => now()->subMinute(),
    ]);

    // Revoked
    [$revokedInvite, $revokedToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Revoked',
        'email' => 'revoked@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    $revokedInvite->revoke();

    // Accepted
    [$acceptedInvite, $acceptedToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Accepted',
        'email' => 'accepted@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    $acceptedInvite->accept();

    $wrongToken = Str::random(40);

    $bodies = [];

    foreach ([$expiredToken, $revokedToken, $acceptedToken, $wrongToken] as $badToken) {
        $response = $this->get(route('invitations.show', ['token' => $badToken]));
        $response->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('data-test="invalid-invitation"', false)
            ->assertSee('This invitation is no longer valid. Ask your school to send a new one.')
            ->assertDontSee($school->name)
            ->assertDontSee('school.in');

        $strippedBody = preg_replace(
            '/(<head\b.*?<\/head>|<script\b.*?<\/script>|<!--\s*Livewire Scripts\s*-->)/si',
            '',
            $response->getContent(),
        );
        $bodies[] = trim((string) preg_replace('/\s+/', ' ', (string) $strippedBody));
    }

    expect($bodies[0])->not->toBe('')
        ->and($bodies[0])->toBe($bodies[1])
        ->and($bodies[1])->toBe($bodies[2])
        ->and($bodies[2])->toBe($bodies[3]);

    // GET on a valid token with matching logged-in user (Case C) NEVER accepts without POST.
    $invitedUser = User::factory()->create(['email' => 'linkscanner@school.in']);
    ['invitation' => $validInvite, 'rawToken' => $validToken] = createPendingStaffInvite(
        email: 'linkscanner@school.in',
        role: SchoolRole::Teacher,
        school: $school,
    );

    $membershipCountBefore = Membership::count();

    $redirectResponse = $this->actingAs($invitedUser)
        ->get(route('invitations.show', ['token' => $validToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $redirectQuery);
    $slot = (string) ($redirectQuery['slot'] ?? '');
    $acceptUrl = route('invitations.accept', ['slot' => $slot]);

    $redirectResponse->assertRedirect($acceptUrl);

    $this->actingAs($invitedUser)
        ->get($acceptUrl)
        ->assertOk()
        ->assertSee('Accept invitation');

    expect(Membership::count())->toBe($membershipCountBefore)
        ->and($validInvite->fresh()->accepted_at)->toBeNull();
});

it('creates exactly one membership when accepting twice', function () {
    $user = User::factory()->create(['email' => 'double@school.in']);

    ['school' => $school, 'invitation' => $invitation, 'rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'double@school.in',
        role: SchoolRole::Teacher,
    );

    $action = app(AcceptInvitation::class);

    $result = $action->handle($rawToken, $user);
    expect($result['membership'])->toBeInstanceOf(Membership::class);

    expect(fn () => $action->handle($rawToken, $user))
        ->toThrow(InvalidInvitationException::class, 'This invitation is no longer valid. Ask your school to send a new one.');

    // Submitting a stale Livewire screen falls back cleanly to generic invalid state without throwing.
    $staleSlot = 'staleslot1234567890abcd';
    $this->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$staleSlot => Invitation::hashToken($rawToken)]]);

    Livewire::actingAs($user)
        ->withQueryParams(['slot' => $staleSlot])
        ->test(AcceptInvitationPage::class)
        ->call('acceptExisting')
        ->assertSee('This invitation is no longer valid. Ask your school to send a new one.');

    expect(Membership::where('school_id', $school->id)->where('user_id', $user->id)->count())->toBe(1)
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('removes the token from the redirect URL, enforces Referrer-Policy: no-referrer, and throttles token lookups at 120 per minute per IP', function () {
    ['rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'ratelimit@school.in',
        role: SchoolRole::Teacher,
    );

    $redirectResponse = $this->get(route('invitations.show', ['token' => $rawToken]));
    $redirectLocation = (string) $redirectResponse->headers->get('Location');

    $redirectResponse->assertRedirect()
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($redirectLocation)->toContain('/invitations/accept?slot=')
        ->and($redirectLocation)->not->toContain($rawToken);

    // 119 more requests reach the limit of 120/minute; 121st request is throttled with 429.
    for ($attempt = 2; $attempt <= 120; $attempt++) {
        $this->get(route('invitations.show', ['token' => $rawToken]))
            ->assertRedirect();
    }

    $this->get(route('invitations.show', ['token' => $rawToken]))
        ->assertTooManyRequests();
});

it('throttles invitation token lookups per IPv6 /64 network instead of per address', function () {
    ['rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'ipv6@school.in',
        role: SchoolRole::Teacher,
    );

    for ($attempt = 1; $attempt <= 120; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => "2401:4900:1c3a:abcd::{$attempt}"])
            ->get(route('invitations.show', ['token' => $rawToken]))
            ->assertRedirect();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abcd::ffff'])
        ->get(route('invitations.show', ['token' => $rawToken]))
        ->assertTooManyRequests();

    $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abce::1'])
        ->get(route('invitations.show', ['token' => $rawToken]))
        ->assertRedirect();
});

it('isolates concurrent invitation tabs in separate session slots so Tab 2 cannot overwrite Tab 1', function () {
    ['school' => $schoolA, 'invitation' => $inviteA, 'rawToken' => $tokenA] = createPendingStaffInvite(
        email: 'tab.one@school.in',
        name: 'Tab One User',
        role: SchoolRole::Teacher,
    );
    ['school' => $schoolB, 'invitation' => $inviteB, 'rawToken' => $tokenB] = createPendingStaffInvite(
        email: 'tab.two@school.in',
        name: 'Tab Two User',
        role: SchoolRole::Accountant,
    );

    $responseA = $this->get(route('invitations.show', ['token' => $tokenA]));
    parse_str((string) parse_url((string) $responseA->headers->get('Location'), PHP_URL_QUERY), $queryA);
    $slotA = (string) ($queryA['slot'] ?? '');

    $responseB = $this->get(route('invitations.show', ['token' => $tokenB]));
    parse_str((string) parse_url((string) $responseB->headers->get('Location'), PHP_URL_QUERY), $queryB);
    $slotB = (string) ($queryB['slot'] ?? '');

    expect($slotA)->not->toBe('')
        ->and($slotB)->not->toBe('')
        ->and($slotA)->not->toBe($slotB);

    // Accepting Tab 1 after opening Tab 2 must accept Invitation A and leave Invitation B intact.
    Livewire::withQueryParams(['slot' => $slotA])
        ->test(AcceptInvitationPage::class)
        ->assertSet('expectedInvitationId', $inviteA->id)
        ->set('name', 'Tab One User')
        ->set('password', 'StrongPass#2026')
        ->set('password_confirmation', 'StrongPass#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', ['school' => $schoolA->id]));

    expect($inviteA->fresh()?->isAccepted())->toBeTrue()
        ->and($inviteB->fresh()?->isPending())->toBeTrue()
        ->and(session(ShowInvitationController::SESSION_TOKENS_KEY))->toHaveKey($slotB)
        ->and(session(ShowInvitationController::SESSION_TOKENS_KEY))->not->toHaveKey($slotA)
        ->and(User::where('email', 'tab.two@school.in')->exists())->toBeFalse()
        ->and($schoolB->memberships()->count())->toBe(1);
});

it('rejects staff invitations that lack an email address even when mobile is populated', function () {
    $school = School::factory()->active()->create();
    $this->seed(PermissionSeeder::class);

    [$mobileStaffInvite, $rawToken] = Invitation::createWithToken([
        'school_id' => $school->id,
        'name' => 'Mobile Only Staff',
        'email' => null,
        'mobile' => '9876543210',
        'role' => SchoolRole::Teacher,
    ]);

    $slot = 'mobileslot1234567890abc';
    $this->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$slot => Invitation::hashToken($rawToken)]])
        ->get(route('invitations.accept', ['slot' => $slot]))
        ->assertOk()
        ->assertSee('data-test="invalid-invitation"', false);

    expect(fn () => app(AcceptInvitation::class)->handle($rawToken, null, [
        'name' => 'Mobile Only Staff',
        'password' => 'StrongPass#2026',
    ]))->toThrow(InvalidInvitationException::class);

    expect($mobileStaffInvite->fresh()?->isPending())->toBeTrue();
});

it('allows an existing staff member from another school to accept an invitation into a second school', function () {
    $schoolA = School::factory()->active()->create(['name' => 'School Alpha']);
    $schoolB = School::factory()->active()->create(['name' => 'School Beta']);
    $this->seed(PermissionSeeder::class);

    $existingOwnerB = User::factory()->create(['email' => 'multi.staff@school.in', 'email_verified_at' => now()]);
    $membershipB = Membership::factory()->active()->for($schoolB)->for($existingOwnerB)->create();
    StaffProfile::factory()->active()->for($schoolB)->for($membershipB)->create();

    setPermissionsTeamId($schoolB->id);
    $existingOwnerB->assignRole(SchoolRole::Owner->value);
    setPermissionsTeamId(null);

    ['invitation' => $invitation, 'rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'multi.staff@school.in',
        name: 'Multi School Staff',
        role: SchoolRole::Teacher,
        school: $schoolA,
    );

    $result = app(AcceptInvitation::class)->handle($rawToken, $existingOwnerB);

    expect($result['school']->id)->toBe($schoolA->id)
        ->and($result['membership']->school_id)->toBe($schoolA->id)
        ->and($result['membership']->staffProfile?->isActive())->toBeTrue()
        ->and($existingOwnerB->fresh()?->staffRoleForSchool($schoolA->id))->toBe(SchoolRole::Teacher)
        ->and($existingOwnerB->fresh()?->staffRoleForSchool($schoolB->id))->toBe(SchoolRole::Owner)
        ->and($invitation->fresh()?->isAccepted())->toBeTrue();
});

it('throttles Livewire invitation acceptance attempts by IPv6 /64 network across actions', function () {
    $school = School::factory()->active()->create();
    ['rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'ipv6.accept@school.in',
        name: 'IPv6 Invite',
        role: SchoolRole::Teacher,
        school: $school,
    );

    $slot = 'ipv6acceptslot123456789';

    for ($attempt = 1; $attempt <= 10; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => "2401:4900:1c3a:abcd::{$attempt}"])
            ->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$slot => Invitation::hashToken($rawToken)]]);

        Livewire::withQueryParams(['slot' => $slot])
            ->test(AcceptInvitationPage::class)
            ->set('name', 'IPv6 Invite')
            ->set('password', 'short')
            ->set('password_confirmation', 'short')
            ->set('terms', true)
            ->call('registerAndAccept')
            ->assertHasErrors(['password']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abcd::ffff'])
        ->withSession([ShowInvitationController::SESSION_TOKENS_KEY => [$slot => Invitation::hashToken($rawToken)]]);

    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->call('acceptExisting')
        ->assertHasErrors(['invitation']);
});

it('rejects guardian-bound, non-staff, mismatched-school, and non-pending invitations in AcceptStaffInvitation', function () {
    $this->seed(PermissionSeeder::class);

    $schoolA = School::factory()->active()->create();
    $schoolB = School::factory()->active()->create();
    $guardian = Guardian::factory()->for($schoolA)->create();
    $action = app(AcceptStaffInvitation::class);

    [$guardianBoundInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'guardian_id' => $guardian->id,
        'name' => 'Guardian Bound',
        'email' => 'guardian.bound@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    [$parentRoleInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'name' => 'Parent Role',
        'email' => 'parent.role@school.in',
        'role' => SchoolRole::Parent,
    ]);

    [$otherSchoolInvite] = Invitation::createWithToken([
        'school_id' => $schoolB->id,
        'name' => 'Wrong School',
        'email' => 'wrong.school@school.in',
        'role' => SchoolRole::Teacher,
    ]);

    [$revokedInvite] = Invitation::createWithToken([
        'school_id' => $schoolA->id,
        'name' => 'Revoked Invite',
        'email' => 'revoked.direct@school.in',
        'role' => SchoolRole::Teacher,
    ]);
    $revokedInvite->revoke();

    foreach ([$guardianBoundInvite, $parentRoleInvite, $otherSchoolInvite, $revokedInvite] as $invalidInvitation) {
        expect(fn () => $action->handle($schoolA, $invalidInvitation, null, [
            'name' => $invalidInvitation->name,
            'password' => 'StrongPass#2026',
        ]))->toThrow(InvalidInvitationException::class);
    }

    expect(User::whereIn('email', [
        'guardian.bound@school.in',
        'parent.role@school.in',
        'wrong.school@school.in',
        'revoked.direct@school.in',
    ])->exists())->toBeFalse();
});

it('blocks BiDi, control, and zero-width space characters in guest acceptance name while allowing Indic joiners (SEC-2)', function () {
    ['rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'safename@school.in',
        name: 'Safe Name',
        role: SchoolRole::Teacher,
    );

    $redirectResponse = $this->get(route('invitations.show', ['token' => $rawToken]));
    parse_str((string) parse_url((string) $redirectResponse->headers->get('Location'), PHP_URL_QUERY), $query);
    $slot = (string) ($query['slot'] ?? '');

    foreach (["Evil\u{202E}Name", "Evil\u{200B}Name", "Evil\x07Name"] as $unsafeName) {
        Livewire::withQueryParams(['slot' => $slot])
            ->test(AcceptInvitationPage::class)
            ->set('name', $unsafeName)
            ->set('password', 'StrongPass#2026')
            ->set('password_confirmation', 'StrongPass#2026')
            ->set('terms', true)
            ->call('registerAndAccept')
            ->assertHasErrors(['name']);
    }

    // Indic ZWJ (U+200D) remains allowed for valid Indian-script names.
    Livewire::withQueryParams(['slot' => $slot])
        ->test(AcceptInvitationPage::class)
        ->set('name', "मीरा\u{200D} जोशी")
        ->set('password', 'StrongPass#2026')
        ->set('password_confirmation', 'StrongPass#2026')
        ->set('terms', true)
        ->call('registerAndAccept')
        ->assertHasNoErrors();
});

it('skips new-account input validation when AcceptInvitation targets an existing staff user email (BUG-4)', function () {
    User::factory()->create(['email' => 'already.exists@school.in']);
    ['rawToken' => $rawToken] = createPendingStaffInvite(
        email: 'already.exists@school.in',
        role: SchoolRole::Teacher,
    );

    try {
        app(AcceptInvitation::class)->handle($rawToken, null, [
            'name' => '',
            'password' => 'short',
            'terms' => false,
        ]);
        test()->fail('Expected ValidationException for existing account.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('invitation')
            ->and($e->errors()['invitation'][0])->toBe('You already have an account. Log in to accept.')
            ->and($e->errors())->not->toHaveKey('password')
            ->and($e->errors())->not->toHaveKey('name');
    }
});

it('starts the staff profile on the joining date given with the invitation, or on the acceptance day when none was given', function (?string $invitedJoinedAt, string $expectedJoinedAt) {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 11:00:00'));
    ['rawToken' => $rawToken] = createPendingStaffInvite(joinedAt: $invitedJoinedAt);

    $result = app(AcceptInvitation::class)->handle($rawToken, null, [
        'name' => 'Meera Joshi',
        'password' => 'StrongPass#2026',
        'terms' => true,
    ]);

    $staffProfile = StaffProfile::query()
        ->withoutGlobalScope(SchoolScope::class)
        ->where('membership_id', $result['membership']->id)
        ->sole();

    expect($staffProfile->joined_at->toDateString())->toBe($expectedJoinedAt);
})->with([
    'joining date given' => ['2024-06-03', '2024-06-03'],
    'no joining date' => [null, '2026-12-30'],
]);
