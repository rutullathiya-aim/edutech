<?php

use App\Models\School;
use App\Models\User;
use Illuminate\Http\Middleware\TrustHosts;

it('serves the marketing home page on the marketing domain with links into the app domain', function () {
    $this->get('https://edutech.test/')
        ->assertOk()
        ->assertSee('href="https://app.edutech.test/login"', false)
        ->assertSee('href="https://app.edutech.test/register-school"', false);
});

it('redirects login and register typed on the marketing domain to the app domain', function () {
    $this->get('https://edutech.test/login')
        ->assertRedirect('https://app.edutech.test/login');

    $this->get('https://edutech.test/register')
        ->assertRedirect('https://app.edutech.test/register-school');
});

it('does not serve application pages on the marketing domain', function () {
    $school = School::factory()->active()->create();
    $user = User::factory()->create();

    foreach (['/schools', "/{$school->id}/dashboard", '/settings/profile', '/forgot-password'] as $path) {
        $this->actingAs($user)
            ->get('https://edutech.test'.$path)
            ->assertNotFound();
    }
});

it('does not serve the application on an unknown host', function () {
    $this->get('https://evil.test/login')->assertNotFound();
    $this->get('https://app.edutech.test.evil.test/login')->assertNotFound();
});

it('sends guests at the app root to the login page', function () {
    $this->get('https://app.edutech.test/')
        ->assertRedirect(route('login'));
});

it('sends signed-in users at the app root to the school picker', function () {
    $this->actingAs(User::factory()->create())
        ->get('https://app.edutech.test/')
        ->assertRedirect(route('schools.index'));
});

it('sets a parent-domain signed-in marker that lasts as long as the session after login', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $marker = collect($response->headers->getCookies())->firstWhere(fn ($cookie) => $cookie->getName() === 'signed_in');

    expect($marker)->not->toBeNull()
        ->and($marker->getDomain())->toBe('.edutech.test')
        ->and($marker->isHttpOnly())->toBeTrue()
        ->and($marker->isSecure())->toBeTrue()
        ->and($marker->getSameSite())->toBe('lax')
        ->and($marker->getExpiresTime())->toBeLessThanOrEqual(now()->addMinutes(config('session.lifetime'))->getTimestamp());
});

it('keeps the signed-in marker for 30 days when the user chose remember me', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
        'remember' => 'on',
    ]);

    $marker = collect($response->headers->getCookies())->firstWhere(fn ($cookie) => $cookie->getName() === 'signed_in');

    expect($marker->getExpiresTime())->toBeGreaterThanOrEqual(now()->addDays(30)->subMinute()->getTimestamp());
});

it('does not set the signed-in marker when login fails', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertCookieMissing('signed_in');
});

it('removes the signed-in marker from the parent domain on logout', function () {
    $response = $this->actingAs(User::factory()->create())
        ->post(route('logout'));

    $marker = collect($response->headers->getCookies())->firstWhere(fn ($cookie) => $cookie->getName() === 'signed_in');

    expect($marker)->not->toBeNull()
        ->and($marker->getDomain())->toBe('.edutech.test')
        ->and($marker->isCleared())->toBeTrue();
});

it('refreshes the signed-in marker on every signed-in app page, including sessions that began before login set it', function () {
    $response = $this->actingAs(User::factory()->create())
        ->get(route('schools.index'));

    $marker = collect($response->headers->getCookies())->firstWhere(fn ($cookie) => $cookie->getName() === 'signed_in');

    expect($marker)->not->toBeNull()
        ->and($marker->getDomain())->toBe('.edutech.test')
        ->and($marker->isCleared())->toBeFalse();
});

it('does not set the signed-in marker for guests', function () {
    $this->get(route('login'))->assertCookieMissing('signed_in');
});

it('forwards visitors carrying the signed-in marker from the marketing home to the app', function () {
    $this->withCookie('signed_in', '1')
        ->get('https://edutech.test/')
        ->assertRedirect(route('app.home'));
});

it('shows the marketing home when the signed-in marker is missing or not genuine', function () {
    $this->withUnencryptedCookie('signed_in', '1')
        ->get('https://edutech.test/')
        ->assertOk();

    $this->withCookie('signed_in', 'yes')
        ->get('https://edutech.test/')
        ->assertOk();
});

it('trusts only the exact app and marketing hosts', function () {
    $patterns = app(TrustHosts::class)->hosts();

    $isTrusted = static fn (string $host): bool => collect($patterns)
        ->contains(static fn (string $pattern): bool => preg_match('{'.$pattern.'}i', $host) === 1);

    expect($isTrusted('app.edutech.test'))->toBeTrue()
        ->and($isTrusted('edutech.test'))->toBeTrue()
        ->and($isTrusted('evil.test'))->toBeFalse()
        ->and($isTrusted('appxedutech.test'))->toBeFalse()
        ->and($isTrusted('app.edutech.test.evil.test'))->toBeFalse()
        ->and($isTrusted('school.edutech.test'))->toBeFalse();
});
