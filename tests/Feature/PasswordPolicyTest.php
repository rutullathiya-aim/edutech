<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Fake the Have I Been Pwned range API, reporting the given passwords as breached.
 *
 * @param  list<string>  $breachedPasswords
 */
function fakePwnedPasswords(array $breachedPasswords = []): void
{
    $lines = array_map(
        fn (string $password): string => substr(strtoupper(sha1($password)), 5).':1000',
        $breachedPasswords,
    );

    Http::fake(['api.pwnedpasswords.com/*' => Http::response(implode("\n", $lines))]);
}

function passesPasswordPolicyIn(string $environment, string $password): bool
{
    app()->detectEnvironment(fn (): string => $environment);

    return Validator::make(['password' => $password], ['password' => Password::default()])->passes();
}

test('production accepts a long lowercase passphrase without symbols or numbers', function () {
    fakePwnedPasswords();

    expect(passesPasswordPolicyIn('production', 'mango tree near school gate'))->toBeTrue();
});

test('production rejects passwords shorter than 12 characters', function () {
    fakePwnedPasswords();

    expect(passesPasswordPolicyIn('production', 'Ab1!efghijk'))->toBeFalse();
});

test('the breached-password check gives up after five seconds', function () {
    $timeout = null;

    Http::fake(function ($request, array $options) use (&$timeout) {
        $timeout = $options['timeout'] ?? null;

        return Http::response('');
    });

    passesPasswordPolicyIn('production', 'mango tree near school gate');

    expect($timeout)->toBe(5);
});

test('production rejects a password found in a data breach', function () {
    fakePwnedPasswords(['school principal 2026']);

    expect(passesPasswordPolicyIn('production', 'school principal 2026'))->toBeFalse();
});

test('every environment except local and testing checks for breached passwords', function (string $environment) {
    fakePwnedPasswords(['school principal 2026']);

    expect(passesPasswordPolicyIn($environment, 'school principal 2026'))->toBeFalse();
})->with([
    'staging' => ['staging'],
    'mistyped production' => ['Production'],
]);

test('local machines and tests require 12 characters but skip the breached-password check', function (string $environment) {
    Http::fake();

    expect(passesPasswordPolicyIn($environment, '12345678'))->toBeFalse()
        ->and(passesPasswordPolicyIn($environment, 'mango tree near school gate'))->toBeTrue();

    Http::assertNothingSent();
})->with([
    'local' => ['local'],
    'testing' => ['testing'],
]);
