<?php

use App\Support\IndianDate;
use Carbon\CarbonImmutable;

test('IndianDate uses fixed Asia/Kolkata timezone and computes IST calendar today across UTC midnight', function () {
    CarbonImmutable::setTestNow('2026-11-26 23:30:00 UTC');

    try {
        expect(IndianDate::TIMEZONE)->toBe('Asia/Kolkata')
            ->and(IndianDate::today()->toDateString())->toBe('2026-11-27');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('IndianDate::parseDatabaseDate parses valid YYYY-MM-DD strings with optional whitespace', function () {
    $parsed = IndianDate::parseDatabaseDate(' 2026-04-01 ');

    expect($parsed)->toBeInstanceOf(CarbonImmutable::class)
        ->and($parsed?->toDateString())->toBe('2026-04-01');
});

test('IndianDate::parseDatabaseDate rejects null, blank, non-ISO, and calendar-rollover dates', function (?string $invalid) {
    expect(IndianDate::parseDatabaseDate($invalid))->toBeNull();
})->with([
    'null' => [null],
    'empty string' => [''],
    'whitespace' => ['   '],
    'indian slash format' => ['01/04/2026'],
    'unpadded month and day' => ['2026-4-1'],
    'impossible feb day' => ['2026-02-30'],
    'invalid month' => ['2026-13-01'],
]);

test('IndianDate::format formats YYYY-MM-DD strings and handles empty values', function () {
    expect(IndianDate::format('2026-04-01'))->toBe('01/04/2026')
        ->and(IndianDate::format(''))->toBe('')
        ->and(IndianDate::format(null))->toBe('');
});
