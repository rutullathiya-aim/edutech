<?php

use App\Actions\Schools\RegisterSchool;
use App\Enums\IndianState;
use App\Enums\MembershipStatus;
use App\Enums\SchoolBoard;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Livewire\Schools\Register;
use App\Models\Activity;
use App\Models\GradeScale;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Exceptions\RoleDoesNotExist;

/**
 * Valid registration payload helper for school registration tests.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validSchoolRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'school_name' => 'Nalanda Public School',
        'state' => IndianState::Gujarat->value,
        'city' => 'Ahmedabad',
        'board' => SchoolBoard::Cbse->value,
        'name' => 'Aarav Mehta',
        'email' => 'aarav@nalanda.edu.in',
        'mobile' => '9876543210',
        'password' => 'SecurePass#2026',
        'password_confirmation' => 'SecurePass#2026',
        'terms' => true,
    ], $overrides);
}

/**
 * Valid registration input keyed for the component's `form` object.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function registrationFormInput(array $overrides = []): array
{
    return collect(validSchoolRegistrationPayload($overrides))
        ->mapWithKeys(fn (mixed $value, string $field): array => ["form.{$field}" => $value])
        ->all();
}

/**
 * Make the requests the app handles come from whichever IP address is passed to the returned setter.
 *
 * Livewire test requests always come from 127.0.0.1 and skip middleware, so the
 * address is set on each new request as it is bound into the container.
 *
 * @return Closure(string): void
 */
function fakeClientIp(): Closure
{
    $clientIp = '127.0.0.1';

    app()->rebinding('request', function ($app, Request $request) use (&$clientIp): void {
        $request->server->set('REMOTE_ADDR', $clientIp);
    });

    return function (string $ip) use (&$clientIp): void {
        $clientIp = $ip;
    };
}

it('renders the school registration screen for guests', function () {
    $this->get(route('schools.register'))
        ->assertOk()
        ->assertSee('Register your school');
});

it('shows the minimum password length the current policy requires', function () {
    Livewire::test(Register::class)
        ->assertSee('At least 12 characters.');
});

it('redirects authenticated users away from school registration to /schools', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('schools.register'))
        ->assertRedirect(route('schools.index'));
});

it('registers a school, owner, membership, Owner role, CBSE grade scale, audit log, and queues verification email', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    $otherSchool = School::factory()->active()->create();

    $component = Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register');

    $component->assertHasNoErrors()
        ->assertRedirect(route('verification.notice'));

    /** @var User|null $user */
    $user = User::where('email', 'aarav@nalanda.edu.in')->first();
    /** @var School|null $school */
    $school = School::where('name', 'Nalanda Public School')->first();

    expect($user)->not->toBeNull()
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->mobile)->toBe('+919876543210')
        ->and($school)->not->toBeNull()
        ->and($school->status)->toBe(SchoolStatus::Trial)
        ->and($school->state)->toBe(IndianState::Gujarat)
        ->and($school->city)->toBe('Ahmedabad')
        ->and($school->board)->toBe(SchoolBoard::Cbse)
        ->and($school->trial_ends_at?->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'))
        ->toBe(now('Asia/Kolkata')->addDays(30)->format('Y-m-d 23:59:59'));

    $membership = Membership::where('school_id', $school->id)
        ->where('user_id', $user->id)
        ->first();

    expect($membership)->not->toBeNull()
        ->and($membership->status)->toBe(MembershipStatus::Active);

    setPermissionsTeamId($school->id);
    $user->unsetRelation('roles');
    expect($user->hasRole(SchoolRole::Owner->value))->toBeTrue();

    setPermissionsTeamId($otherSchool->id);
    $user->unsetRelation('roles');
    expect($user->hasRole(SchoolRole::Owner->value))->toBeFalse();
    setPermissionsTeamId(null);

    /** @var Activity|null $activity */
    $activity = Activity::where('event', 'school_registered')->latest('id')->first();

    expect($activity)->not->toBeNull()
        ->and($activity->school_id)->toBe($school->id)
        ->and($activity->subject_id)->toBe($school->id)
        ->and($activity->causer_id)->toBe($user->id)
        ->and($activity->properties?->get('terms_version'))->toBe(config('schools.terms_version'))
        ->and($activity->properties?->get('terms_accepted_at'))->not->toBeNull()
        ->and($activity->properties?->get('terms_accepted_ip'))->toBe('127.0.0.1')
        ->and($activity->properties?->get('terms_accepted_user_agent'))->toBeString()->not->toBeEmpty()
        ->and(json_encode($activity->toArray()))->not->toContain('SecurePass#2026');

    $standardScale = GradeScale::query()
        ->withoutGlobalScopes()
        ->where('school_id', $school->id)
        ->with(['bands' => fn ($query) => $query->withoutGlobalScopes()])
        ->sole();

    expect($standardScale->name)->toBe(GradeScale::STANDARD_NAME)
        ->and($standardScale->is_default)->toBeTrue()
        ->and($standardScale->bands->map(fn ($band) => ['grade' => $band->grade, 'min_percent' => $band->min_percent])->all())
        ->toBe(GradeScale::STANDARD_BANDS);

    $this->assertAuthenticatedAs($user);
    Notification::assertSentTo($user, VerifyEmailNotification::class);
});

it('allows optional education board to be omitted during registration', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    Livewire::test(Register::class)
        ->set(registrationFormInput(['board' => '']))
        ->call('register')
        ->assertHasNoErrors()
        ->assertRedirect(route('verification.notice'));

    $school = School::where('name', 'Nalanda Public School')->first();

    expect($school)->not->toBeNull()
        ->and($school->board)->toBeNull();
});

it('queues an encrypted verification email payload on registration', function () {
    $this->seed(RoleSeeder::class);
    config(['queue.default' => 'database']);

    Livewire::test(Register::class)
        ->set(registrationFormInput(['email' => 'encrypted_owner@nalanda.edu.in']))
        ->call('register')
        ->assertHasNoErrors();

    $job = DB::table('jobs')->latest('id')->first();
    $this->assertNotNull($job);

    /** @var array{data: array{command: string}} $payload */
    $payload = json_decode((string) $job->payload, true);
    $decrypted = unserialize(decrypt($payload['data']['command']));

    expect($decrypted)->toBeInstanceOf(SendQueuedNotifications::class)
        ->and($decrypted->notification)->toBeInstanceOf(VerifyEmailNotification::class)
        ->and((string) $job->payload)->not->toContain('encrypted_owner@nalanda.edu.in');
});

it('rejects invalid school registration fields', function (string $field, mixed $value) {
    $this->seed(RoleSeeder::class);
    User::factory()->create(['email' => 'taken@nalanda.edu.in']);

    $overrides = [$field => $value];
    if ($field === 'password') {
        $overrides['password_confirmation'] = $value;
    }

    Livewire::test(Register::class)
        ->set(registrationFormInput($overrides))
        ->call('register')
        ->assertHasErrors(["form.{$field}"]);

    $this->assertDatabaseCount('schools', 0);
})->with([
    'missing school name' => ['school_name', ''],
    'missing city' => ['city', ''],
    'invalid state' => ['state', 'California'],
    'invalid mobile' => ['mobile', '12345'],
    'weak password' => ['password', 'short'],
    'duplicate email' => ['email', 'taken@nalanda.edu.in'],
    'terms not accepted' => ['terms', false],
    'email without a real domain' => ['email', 'owner@localhost'],
    'email with a look-alike Cyrillic letter' => ['email', "owner@n\u{0430}landa.edu.in"],
    'owner name with a hidden right-to-left override' => ['name', "Priya \u{202E}Sharma"],
]);

it('rolls back user, school, membership, and audit entries when roles are not seeded', function () {
    Notification::fake();

    $action = app(RegisterSchool::class);

    expect(fn () => $action->handle(validSchoolRegistrationPayload()))
        ->toThrow(RoleDoesNotExist::class);

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('schools', 0);
    $this->assertDatabaseCount('memberships', 0);
    $this->assertDatabaseCount('activity_log', 0);
    expect(getPermissionsTeamId())->toBeNull();
    Notification::assertNothingSent();
});

it('ignores mass-assignment attempts for status, trial_ends_at, and student_limit', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    $action = app(RegisterSchool::class);

    ['school' => $school, 'user' => $user] = $action->handle(validSchoolRegistrationPayload([
        'status' => SchoolStatus::Active->value,
        'trial_ends_at' => now()->addYears(10)->toDateTimeString(),
        'student_limit' => 9999,
        'is_platform_admin' => true,
    ]));

    expect($school->status)->toBe(SchoolStatus::Trial)
        ->and($school->trial_ends_at?->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'))
        ->toBe(now('Asia/Kolkata')->addDays(30)->format('Y-m-d 23:59:59'))
        ->and($school->student_limit)->toBeNull()
        ->and($user->is_platform_admin)->toBeFalse();
});

it('resets Spatie permissions team ID back to null after RegisterSchool action completes', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    setPermissionsTeamId(null);

    app(RegisterSchool::class)->handle(validSchoolRegistrationPayload());

    expect(getPermissionsTeamId())->toBeNull();
});

it('does not block a fourth valid attempt after three validation failures', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        Livewire::test(Register::class)
            ->set(registrationFormInput(['mobile' => '12345']))
            ->call('register')
            ->assertHasErrors(['form.mobile']);
    }

    Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register')
        ->assertHasNoErrors()
        ->assertRedirect(route('verification.notice'));

    $this->assertDatabaseCount('schools', 1);
});

it('refuses the fourth successful registration from the same IP within a day', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        Livewire::test(Register::class)
            ->set(registrationFormInput([
                'school_name' => "Rate School {$attempt}",
                'email' => "owner{$attempt}@nalanda.edu.in",
                'mobile' => '987654321'.$attempt,
            ]))
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect(route('verification.notice'));

        auth()->logout();
    }

    Livewire::test(Register::class)
        ->set(registrationFormInput([
            'school_name' => 'Fourth Rate School',
            'email' => 'owner4@nalanda.edu.in',
            'mobile' => '9876543214',
        ]))
        ->call('register')
        ->assertHasErrors(['throttle'])
        ->assertSee('Too many schools registered from this network today. Please try again in 24 hours.');

    $this->assertDatabaseCount('schools', 3);
    $this->assertDatabaseMissing('schools', ['name' => 'Fourth Rate School']);
});

it('blocks the 31st attempt from one IP within an hour even with different emails', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    for ($attempt = 1; $attempt <= 30; $attempt++) {
        Livewire::test(Register::class)
            ->set(registrationFormInput([
                'email' => "enum{$attempt}@nalanda.edu.in",
                'mobile' => '12345',
            ]))
            ->call('register')
            ->assertHasErrors(['form.mobile']);
    }

    Livewire::test(Register::class)
        ->set(registrationFormInput([
            'email' => 'enum31@nalanda.edu.in',
        ]))
        ->call('register')
        ->assertHasErrors(['throttle']);

    $this->assertDatabaseCount('schools', 0);
});

it('limits IPv6 visitors by their /64 network instead of by single address', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    $sendRequestsFrom = fakeClientIp();

    for ($attempt = 1; $attempt <= 30; $attempt++) {
        $sendRequestsFrom("2401:4900:1c3a:abcd::{$attempt}");

        Livewire::test(Register::class)
            ->set(registrationFormInput([
                'email' => "rotate{$attempt}@nalanda.edu.in",
                'mobile' => '12345',
            ]))
            ->call('register')
            ->assertHasErrors(['form.mobile']);
    }

    $sendRequestsFrom('2401:4900:1c3a:abcd:ffff:ffff:ffff:ffff');

    Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register')
        ->assertHasErrors(['throttle']);

    $sendRequestsFrom('2401:4900:1c3a:abce::1');

    Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register')
        ->assertHasNoErrors()
        ->assertRedirect(route('verification.notice'));

    $this->assertDatabaseCount('schools', 1);
});

it('gives back the reserved daily slot when a registration fails unexpectedly', function () {
    Notification::fake();

    expect(fn () => Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register'))
        ->toThrow(RoleDoesNotExist::class);

    $this->seed(RoleSeeder::class);

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        Livewire::test(Register::class)
            ->set(registrationFormInput([
                'school_name' => "Retry School {$attempt}",
                'email' => "retry{$attempt}@nalanda.edu.in",
                'mobile' => '987654321'.$attempt,
            ]))
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect(route('verification.notice'));

        auth()->logout();
    }

    $this->assertDatabaseCount('schools', 3);
});

it('counts honeypot submissions toward the hourly IP limit', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    for ($attempt = 1; $attempt <= 30; $attempt++) {
        Livewire::test(Register::class)
            ->set(registrationFormInput())
            ->set('extraFields.hp_reference', 'https://spam.example.com')
            ->call('register')
            ->assertForbidden();
    }

    Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register')
        ->assertHasErrors(['throttle']);

    $this->assertDatabaseCount('schools', 0);
});

it('does not create a second account when a signed-in user submits the form', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(Register::class)
        ->set(registrationFormInput())
        ->call('register')
        ->assertRedirect(route('schools.index'));

    $this->assertDatabaseCount('users', 1);
    $this->assertDatabaseCount('schools', 0);
    $this->assertAuthenticatedAs($user);
});

it('never stores the attempted email address in the rate-limit cache', function () {
    $this->seed(RoleSeeder::class);
    config(['cache.limiter' => 'database']);
    app()->forgetInstance(RateLimiter::class);
    RateLimiterFacade::clearResolvedInstance(RateLimiter::class);

    Livewire::test(Register::class)
        ->set(registrationFormInput(['email' => 'private.owner@nalanda.edu.in', 'mobile' => '12345']))
        ->call('register')
        ->assertHasErrors(['form.mobile']);

    expect(DB::table('cache')->where('key', 'like', '%register-school-attempt%')->count())->toBeGreaterThan(0)
        ->and(DB::table('cache')->where('key', 'like', '%private.owner%')->exists())->toBeFalse();
});

it('clears an earlier rate-limit message once the visitor may try again', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    $component = Livewire::test(Register::class)
        ->set(registrationFormInput(['mobile' => '12345']));

    for ($attempt = 1; $attempt <= 31; $attempt++) {
        $component->call('register');
    }

    $component->assertHasErrors(['throttle']);

    $this->travel(61)->minutes();

    $this->mock(RegisterSchool::class)
        ->shouldReceive('handle')
        ->once()
        ->andThrow((new UniqueConstraintViolationException(
            'mysql',
            'insert into `users` (`email`) values (?)',
            ['aarav@nalanda.edu.in'],
            new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'aarav@nalanda.edu.in\' for key \'users.email\''),
        ))->setColumns(['email']));

    $component->set(registrationFormInput())
        ->call('register')
        ->assertHasErrors(['form.email'])
        ->assertHasNoErrors(['throttle']);
});

it('clears password fields when registration validation fails', function () {
    $this->seed(RoleSeeder::class);

    Livewire::test(Register::class)
        ->set(registrationFormInput(['email' => 'not-an-email']))
        ->call('register')
        ->assertHasErrors(['form.email'])
        ->assertSet('form.password', '')
        ->assertSet('form.password_confirmation', '');
});

it('turns a concurrent unique-constraint race into an email validation error', function () {
    $this->seed(RoleSeeder::class);

    $exception = (new UniqueConstraintViolationException(
        'mysql',
        'insert into `users` (`email`) values (?)',
        ['aarav@nalanda.edu.in'],
        new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'aarav@nalanda.edu.in\' for key \'users.email\''),
    ))->setColumns(['email']);

    $this->mock(RegisterSchool::class)
        ->shouldReceive('handle')
        ->once()
        ->andThrow($exception);

    Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register')
        ->assertHasErrors(['form.email' => __('validation.unique', ['attribute' => 'email'])])
        ->assertSet('form.password', '')
        ->assertSet('form.password_confirmation', '');
});

it('rejects a submission that fills the hidden honeypot field without creating any records', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    Log::spy();

    Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->set('extraFields.hp_reference', 'https://spam.example.com')
        ->call('register')
        ->assertForbidden();

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'Spam submission blocked by honeypot.'
            && $context['ip'] === '127.0.0.1'
            && ! str_contains(json_encode($context), 'spam.example.com'));

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('schools', 0);
    $this->assertDatabaseCount('memberships', 0);
    $this->assertGuest();
    Notification::assertNothingSent();
});

it('rejects a form submitted faster than a person could fill it in', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    config(['honeypot.amount_of_seconds' => 3]);

    Livewire::test(Register::class)
        ->set(registrationFormInput())
        ->call('register')
        ->assertForbidden();

    $this->assertDatabaseCount('schools', 0);
});

it('accepts a form submitted after the minimum fill-in time', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    config(['honeypot.amount_of_seconds' => 3]);

    $component = Livewire::test(Register::class)
        ->set(registrationFormInput());

    $this->travel(4)->seconds();

    $component->call('register')
        ->assertHasNoErrors()
        ->assertRedirect(route('verification.notice'));

    $this->assertDatabaseCount('schools', 1);
});

it('renders the honeypot fields on the registration page', function () {
    $this->get(route('schools.register'))
        ->assertOk()
        ->assertSee('hp_reference_', false)
        ->assertSee('name="valid_from"', false);
});

it('takes a newly registered owner through email verification straight to their school dashboard', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    Livewire::test(Register::class)
        ->set(registrationFormInput([
            'school_name' => 'Saraswati Vidyalaya',
            'email' => 'owner@saraswati.edu.in',
        ]))
        ->call('register')
        ->assertHasNoErrors()
        ->assertRedirect(route('verification.notice'));

    /** @var User $user */
    $user = User::where('email', 'owner@saraswati.edu.in')->firstOrFail();
    /** @var School $school */
    $school = School::where('name', 'Saraswati Vidyalaya')->firstOrFail();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    $this->actingAs($user)
        ->get($verificationUrl)
        ->assertRedirect('/schools?verified=1');

    $this->actingAs($user)
        ->get('/schools?verified=1')
        ->assertRedirect(route('dashboard', ['school' => $school->id]));

    $this->actingAs($user)
        ->get(route('dashboard', ['school' => $school->id]))
        ->assertOk()
        ->assertSee('Dashboard');
});

it('rejects tampered non-string school registration form payloads cleanly with validation errors', function () {
    $this->seed(RoleSeeder::class);

    Livewire::test(Register::class)
        ->set(registrationFormInput([
            'school_name' => ['bad'],
            'email' => ['bad'],
            'mobile' => ['bad'],
            'state' => ['bad'],
            'board' => ['bad'],
        ]))
        ->call('register')
        ->assertHasErrors([
            'form.school_name',
            'form.email',
            'form.mobile',
            'form.state',
            'form.board',
        ]);
});

it('validates direct RegisterSchool action calls including omitted keys, invalid fields, and canonical duplicate email or mobile', function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    $action = app(RegisterSchool::class);

    try {
        $action->handle([]);
        test()->fail('Expected ValidationException when calling RegisterSchool with omitted keys.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKeys([
            'school_name',
            'state',
            'city',
            'name',
            'email',
            'mobile',
            'password',
            'terms',
        ]);
    }

    User::factory()->create([
        'email' => 'taken@nalanda.edu.in',
        'mobile' => '+919876543210',
    ]);

    try {
        $action->handle(validSchoolRegistrationPayload([
            'email' => '  TAKEN@NALANDA.EDU.IN ',
            'mobile' => '09876543210',
        ]));
        test()->fail('Expected ValidationException for duplicate email and mobile.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKeys(['email', 'mobile']);
    }

    expect(fn () => $action->handle(validSchoolRegistrationPayload([
        'terms' => false,
    ])))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('schools', 0);
    $this->assertDatabaseCount('memberships', 0);
    Notification::assertNothingSent();
});
