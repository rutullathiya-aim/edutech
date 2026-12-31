<?php

use App\Enums\MembershipStatus;
use App\Enums\SchoolStatus;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Support\HashedLoginRateLimiter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Features;
use Laravel\Fortify\LoginRateLimiter;

test('login screen renders email or mobile number input as text with username autocomplete', function () {
    $response = $this->get(route('login'));

    $response->assertOk()
        ->assertSee('Email or mobile number')
        ->assertSee('name="email"', false)
        ->assertSee('type="text"', false)
        ->assertSee('autocomplete="username"', false);
});

test('a mobile-only user can authenticate using supported Indian mobile formats', function (string $identifier) {
    $user = User::factory()->mobileOnly('+919876543210')->create([
        'password' => Hash::make('secret-password-123'),
    ]);

    $response = $this->post(route('login.store'), [
        'email' => $identifier,
        'password' => 'secret-password-123',
    ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/schools');

    $this->assertAuthenticatedAs($user);
})->with([
    '10-digit mobile' => ['9876543210'],
    'leading zero mobile' => ['09876543210'],
    'formatted +91 mobile' => ['+91 98765 43210'],
    '12-digit 91 mobile' => ['919876543210'],
]);

test('an email user can authenticate including with mixed-case email', function (string $identifier) {
    $user = User::factory()->create([
        'email' => 'Parent.User@Example.COM',
        'password' => Hash::make('secret-password-123'),
    ]);

    $response = $this->post(route('login.store'), [
        'email' => $identifier,
        'password' => 'secret-password-123',
    ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/schools');

    $this->assertAuthenticatedAs($user);
})->with([
    'lowercase email' => ['parent.user@example.com'],
    'mixed-case email' => ['Parent.User@Example.COM'],
]);

test('failed logins with malformed mobile, wrong password, or passwordless user return identical auth failure', function () {
    User::factory()->mobileOnly('+919876543210')->create([
        'password' => Hash::make('secret-password-123'),
    ]);
    User::factory()->mobileOnly('+919876543211')->create();

    $expectedErrors = ['email' => trans('auth.failed')];

    $this->post(route('login.store'), [
        'email' => '12345',
        'password' => 'secret-password-123',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors($expectedErrors);
    $this->assertGuest();

    $this->post(route('login.store'), [
        'email' => '9876543210',
        'password' => 'wrong-password',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors($expectedErrors);
    $this->assertGuest();

    $this->post(route('login.store'), [
        'email' => '9876543211',
        'password' => 'any-password',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors($expectedErrors);
    $this->assertGuest();
});

test('blank or null password returns normal validation error without leaking mobile user existence', function (string $identifier, ?string $password) {
    User::factory()->mobileOnly('+919876543210')->create([
        'password' => Hash::make('secret-password-123'),
    ]);

    $response = $this->post(route('login.store'), [
        'email' => $identifier,
        'password' => $password,
    ]);

    $response
        ->assertRedirect()
        ->assertSessionHasErrors([
            'password' => trans('validation.required', ['attribute' => 'password']),
        ])
        ->assertSessionDoesntHaveErrors('email');

    $this->assertGuest();
})->with([
    'existing mobile with blank password' => ['9876543210', ''],
    'existing mobile with null password' => ['9876543210', null],
    'unknown mobile with blank password' => ['9876543299', ''],
    'unknown mobile with null password' => ['9876543299', null],
]);

test('five failed attempts split across Indian mobile formats lock out on the sixth attempt', function () {
    $user = User::factory()->mobileOnly('+919876543210')->create([
        'password' => Hash::make('secret-password-123'),
    ]);

    $variants = [
        '9876543210',
        '09876543210',
        '+919876543210',
        '+91 98765 43210',
        '919876543210',
    ];

    foreach ($variants as $index => $variant) {
        $octet = $index + 1;

        $this->withServerVariables(['REMOTE_ADDR' => "2401:4900:1c3a:abcd::{$octet}"])
            ->post(route('login.store'), [
                'email' => $variant,
                'password' => 'wrong-password',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('email');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abcd::ffff'])
        ->post(route('login.store'), [
            'email' => '9876543210',
            'password' => 'secret-password-123',
        ])
        ->assertTooManyRequests();

    $this->assertGuest();

    /** @var ArrayStore $limiterStore */
    $limiterStore = Cache::store('array')->getStore();
    $cachedKeys = implode("\n", array_keys($limiterStore->all()));

    expect($cachedKeys)->not->toBe('')
        ->and($cachedKeys)->not->toContain('9876543210');

    $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abce::1'])
        ->post(route('login.store'), [
            'email' => '+919876543210',
            'password' => 'secret-password-123',
        ])
        ->assertRedirect('/schools');

    $this->assertAuthenticatedAs($user);
});

test('HashedLoginRateLimiter shares throttle buckets across normalized Indian mobile formats without plaintext cache keys', function () {
    $limiter = app(LoginRateLimiter::class);

    expect($limiter)->toBeInstanceOf(HashedLoginRateLimiter::class)
        ->and(HashedLoginRateLimiter::normalizeKeyInput(' 09876543210 '))->toBe('+919876543210')
        ->and(HashedLoginRateLimiter::normalizeKeyInput('+91 98765 43210'))->toBe('+919876543210')
        ->and(HashedLoginRateLimiter::normalizeKeyInput('User@Example.COM'))->toBe('user@example.com');

    $variants = [
        '9876543210',
        '09876543210',
        '+919876543210',
        '+91 98765 43210',
        '919876543210',
    ];

    foreach ($variants as $variant) {
        $request = Request::create('/login', 'POST', ['email' => $variant], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $limiter->increment($request);
    }

    $checkRequest = Request::create('/login', 'POST', ['email' => '9876543210'], [], [], ['REMOTE_ADDR' => '203.0.113.10']);

    expect($limiter->tooManyAttempts($checkRequest))->toBeTrue();

    /** @var ArrayStore $limiterStore */
    $limiterStore = Cache::store('array')->getStore();
    $cachedKeys = implode("\n", array_keys($limiterStore->all()));

    expect($cachedKeys)->not->toContain('9876543210');
});

test('failed login with an unknown mobile logs masked mobile in activity_log without raw phone number', function () {
    $this->post(route('login.store'), [
        'email' => '+91 98765 43210',
        'password' => 'wrong-password',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors('email');

    $activity = Activity::where('event', 'failed_login')->latest()->first();

    expect($activity)->not->toBeNull()
        ->and($activity->subject_id)->toBeNull()
        ->and($activity->properties->get('attempted_mobile'))->toBe('******3210')
        ->and($activity->properties->has('attempted_email'))->toBeFalse();

    $encoded = json_encode($activity->toArray());

    expect($encoded)->not->toContain('9876543210')
        ->and($encoded)->not->toContain('+919876543210')
        ->and($encoded)->not->toContain('+91 98765 43210')
        ->and($encoded)->not->toContain('wrong-password');
});

test('failed login with an existing mobile user logs the user as subject without raw mobile in activity_log', function () {
    $user = User::factory()->mobileOnly('+919876543210')->create([
        'password' => Hash::make('secret-password-123'),
    ]);

    $this->post(route('login.store'), [
        'email' => '09876543210',
        'password' => 'wrong-password',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors('email');

    $activity = Activity::where('event', 'failed_login')->latest()->first();

    expect($activity)->not->toBeNull()
        ->and($activity->subject_type)->toBe(User::class)
        ->and($activity->subject_id)->toBe($user->id)
        ->and($activity->properties)->toBeEmpty();

    $encoded = json_encode($activity->toArray());

    expect($encoded)->not->toContain('09876543210')
        ->and($encoded)->not->toContain('9876543210')
        ->and($encoded)->not->toContain('+919876543210')
        ->and($encoded)->not->toContain('wrong-password');
});

test('a mobile-only user with two-factor enabled is redirected to two-factor challenge', function () {
    if (! Features::canManageTwoFactorAuthentication()) {
        $this->markTestSkipped('Two-factor authentication is not enabled.');
    }

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->mobileOnly('+919876543210')->withTwoFactor()->create([
        'password' => Hash::make('secret-password-123'),
    ]);

    $response = $this->post(route('login.store'), [
        'email' => '9876543210',
        'password' => 'secret-password-123',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('verified mobile-only user can access schools, school dashboard, and verified settings without email verification redirect', function () {
    $schoolA = School::factory()->create(['status' => SchoolStatus::Active]);
    $schoolB = School::factory()->create(['status' => SchoolStatus::Active]);
    $user = User::factory()->mobileOnly('+919876543210')->create();

    Membership::factory()->create([
        'school_id' => $schoolA->id,
        'user_id' => $user->id,
        'status' => MembershipStatus::Active,
    ]);
    Membership::factory()->create([
        'school_id' => $schoolB->id,
        'user_id' => $user->id,
        'status' => MembershipStatus::Active,
    ]);

    $this->actingAs($user)
        ->get(route('schools.index'))
        ->assertOk();

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $schoolA->id]))
        ->assertOk();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk();
});

test('unverified mobile-only user is redirected to contact verification notice without redirect loop and json receives 403', function () {
    $school = School::factory()->create(['status' => SchoolStatus::Active]);
    $user = User::factory()->mobileOnly('+919876543210')->create([
        'mobile_verified_at' => null,
    ]);

    Membership::factory()->create([
        'school_id' => $school->id,
        'user_id' => $user->id,
        'status' => MembershipStatus::Active,
    ]);

    $this->actingAs($user)
        ->get(route('schools.index'))
        ->assertRedirect(route('contact.verification.notice'));

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertRedirect(route('contact.verification.notice'));

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertRedirect(route('contact.verification.notice'));

    $this->actingAs($user)
        ->getJson(route('schools.index'))
        ->assertForbidden();

    $this->actingAs($user)
        ->get(route('contact.verification.notice'))
        ->assertOk()
        ->assertSee(route('profile.edit'), false)
        ->assertSee(route('logout'), false);
});

test('user with unverified email and verified mobile is redirected to email verification notice and json receives 403', function () {
    $school = School::factory()->create(['status' => SchoolStatus::Active]);
    $user = User::factory()->unverified()->withMobile('+919876543210')->create();

    Membership::factory()->create([
        'school_id' => $school->id,
        'user_id' => $user->id,
        'status' => MembershipStatus::Active,
    ]);

    $this->actingAs($user)
        ->get(route('schools.index'))
        ->assertRedirect(route('verification.notice'));

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertRedirect(route('verification.notice'));

    $this->actingAs($user)
        ->getJson(route('schools.index'))
        ->assertForbidden();
});

test('contact verification notice redirects guests to login, unverified email users to email notice, and verified users to schools index', function () {
    $this->get(route('contact.verification.notice'))
        ->assertRedirect(route('login'));

    $verifiedMobileUser = User::factory()->mobileOnly('+919876543210')->create();
    $this->actingAs($verifiedMobileUser)
        ->get(route('contact.verification.notice'))
        ->assertRedirect(route('schools.index'));

    $verifiedEmailUser = User::factory()->create();
    $this->actingAs($verifiedEmailUser)
        ->get(route('contact.verification.notice'))
        ->assertRedirect(route('schools.index'));

    $unverifiedEmailUser = User::factory()->unverified()->create();
    $this->actingAs($unverifiedEmailUser)
        ->get(route('contact.verification.notice'))
        ->assertRedirect(route('verification.notice'));
});
