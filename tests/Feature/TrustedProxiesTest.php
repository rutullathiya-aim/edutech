<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('client-ip-probe', fn (Request $request): string => (string) $request->ip());
});

it('reads the client IP from X-Forwarded-For when the request comes from a trusted proxy', function () {
    config(['trustedproxy.proxies' => '10.0.0.1, 10.0.0.2']);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('client-ip-probe')
        ->assertSeeText('203.0.113.9');
});

it('ignores X-Forwarded-For from a client that is not a trusted proxy', function () {
    config(['trustedproxy.proxies' => '10.0.0.1']);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('client-ip-probe')
        ->assertSeeText('198.51.100.7');
});

it('trusts no proxy when none is configured', function () {
    config(['trustedproxy.proxies' => null]);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeader('X-Forwarded-For', '203.0.113.9')
        ->get('client-ip-probe')
        ->assertSeeText('198.51.100.7');
});
