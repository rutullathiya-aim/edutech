<?php

use App\Support\Money;

test('Money::toPaise parses integers, grouping commas, and up to two decimal places without floating-point errors', function () {
    expect(Money::toPaise('0'))->toBe(0)
        ->and(Money::toPaise('12500'))->toBe(1250000)
        ->and(Money::toPaise('12,500.5'))->toBe(1250050)
        ->and(Money::toPaise('12500.50'))->toBe(1250050)
        ->and(Money::toPaise('1,25,000'))->toBe(12500000)
        ->and(Money::toPaise('1,00,00,000.05'))->toBe(1000000005)
        ->and(Money::toPaise('0.01'))->toBe(1)
        ->and(Money::toPaise('19.99'))->toBe(1999);
});

test('Money::toPaise rejects 3 decimals, negative numbers, letters, and spreadsheet formulas', function (string $invalid) {
    expect(fn () => Money::toPaise($invalid))->toThrow(InvalidArgumentException::class);
})->with([
    'three decimals' => ['12.555'],
    'trailing dot' => ['12.'],
    'empty integer' => ['.50'],
    'negative amount' => ['-100'],
    'plus prefix' => ['+100'],
    'letters' => ['12abc'],
    'currency text' => ['Rs 100'],
    'formula equals' => ['=1+1'],
    'empty string' => ['   '],
    'bad comma' => ['1,,000'],
    'mixed indian international grouping' => ['123,45,678'],
    'bad trailing two-digit group' => ['12,34,56'],
]);

test('Money::format uses Indian digit grouping', function () {
    expect(Money::format(0))->toBe('₹0.00')
        ->and(Money::format(5))->toBe('₹0.05')
        ->and(Money::format(100))->toBe('₹1.00')
        ->and(Money::format(99900))->toBe('₹999.00')
        ->and(Money::format(100000))->toBe('₹1,000.00')
        ->and(Money::format(12500000))->toBe('₹1,25,000.00')
        ->and(Money::format(1000000000))->toBe('₹1,00,00,000.00')
        ->and(Money::format(-50050))->toBe('-₹500.50');
});

test('Money::inWords formats 0, 1, 99, 1 lakh, and 1 crore plus paise accurately', function () {
    expect(Money::inWords(0))->toBe('Rupees Zero Only')
        ->and(Money::inWords(100))->toBe('Rupees One Only')
        ->and(Money::inWords(9900))->toBe('Rupees Ninety-Nine Only')
        ->and(Money::inWords(10000000))->toBe('Rupees One Lakh Only')
        ->and(Money::inWords(12500000))->toBe('Rupees One Lakh Twenty-Five Thousand Only')
        ->and(Money::inWords(1000000000))->toBe('Rupees One Crore Only')
        ->and(Money::inWords(1000000050))->toBe('Rupees One Crore and Fifty Paise Only')
        ->and(Money::inWords(12345678900))->toBe('Rupees Twelve Crore Thirty-Four Lakh Fifty-Six Thousand Seven Hundred Eighty-Nine Only')
        ->and(Money::inWords(101))->toBe('Rupees One and One Paisa Only')
        ->and(Money::inWords(50))->toBe('Rupees Zero and Fifty Paise Only');
});

test('Money::inWords rejects negative paise', function () {
    expect(fn () => Money::inWords(-1))->toThrow(InvalidArgumentException::class);
});
