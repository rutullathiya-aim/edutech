<?php

use App\Support\ClientNetwork;

test('ClientNetwork::fromIp keeps each IPv4 address separate', function () {
    expect(ClientNetwork::fromIp('49.36.12.7'))->toBe('49.36.12.7')
        ->and(ClientNetwork::fromIp('49.36.12.8'))->toBe('49.36.12.8');
});

test('ClientNetwork::fromIp gives every spelling of an IPv6 /64 network the same key', function () {
    expect(ClientNetwork::fromIp('2401:4900:1c3a:abcd:1111:2222:3333:4444'))->toBe('2401:4900:1c3a:abcd::')
        ->and(ClientNetwork::fromIp('2401:4900:1C3A:ABCD:0000:0000:0000:0001'))->toBe('2401:4900:1c3a:abcd::');
});

test('ClientNetwork::fromIp returns unknown for a missing or malformed address', function (?string $ip) {
    expect(ClientNetwork::fromIp($ip))->toBe('unknown');
})->with([
    'missing' => [null],
    'empty' => [''],
    'not an ip' => ['not-an-ip'],
]);
