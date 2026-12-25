<?php

use App\Support\SignedInMarker;
use Laravel\Fortify\Features;

test('the homepage presents each module, the trial length, and links to sign up, log in, contact, and the legal pages', function () {
    config([
        'schools.trial_days' => 45,
        'marketing.contact_email' => 'admissions@example.org',
        'marketing.contact_phone' => '+91 99887 76655',
    ]);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Run your whole school from')
        ->assertSee('Free 45-day trial')
        ->assertSeeInOrder(['Students and admissions', 'Attendance', 'Fees', 'Staff and roles', 'Academics', 'Parent portal'])
        ->assertSee('href="'.route('schools.register').'"', false)
        ->assertSee('href="'.route('login').'"', false)
        ->assertSee('href="'.route('marketing.terms').'"', false)
        ->assertSee('href="'.route('marketing.privacy').'"', false)
        ->assertSee('href="mailto:admissions@example.org"', false)
        ->assertSee('href="tel:+919988776655"', false)
        ->assertSee('<meta name="description"', false)
        ->assertSee('<link rel="canonical" href="'.route('home').'"', false)
        ->assertDontSee('noindex');
});

test('the homepage forwards a browser that recently signed in to the app', function () {
    $this->withCookie(SignedInMarker::COOKIE, '1')
        ->get(route('home'))
        ->assertRedirect(route('app.home'));
});

test('the legal pages are marked as drafts and kept out of search results', function (string $routeName, string $heading) {
    $this->get(route($routeName))
        ->assertOk()
        ->assertSee($heading)
        ->assertSee('data-test="legal-draft-notice"', false)
        ->assertSee('<meta name="robots" content="noindex"', false)
        ->assertSee('Version '.config('schools.terms_version'));
})->with([
    'terms of service' => ['marketing.terms', 'Terms of Service'],
    'privacy policy' => ['marketing.privacy', 'Privacy Policy'],
]);

test('the public pages only mention passkeys while passkey sign-in is switched on', function (string $routeName) {
    config(['fortify.features' => [Features::twoFactorAuthentication()]]);

    $this->get(route($routeName))
        ->assertOk()
        ->assertDontSee('passkey', false);

    config(['fortify.features' => [Features::twoFactorAuthentication(), Features::passkeys()]]);

    $this->get(route($routeName))
        ->assertOk()
        ->assertSee('passkeys', false);
})->with(['marketing.home' => ['home'], 'terms' => ['marketing.terms'], 'privacy' => ['marketing.privacy']]);

test('school registration links to the terms and privacy pages it asks owners to accept', function () {
    $this->get(route('schools.register'))
        ->assertOk()
        ->assertSee('href="'.route('marketing.terms').'"', false)
        ->assertSee('href="'.route('marketing.privacy').'"', false);
});
