<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Pure integer Indian Rupee/paise money parser, formatter, and words converter (never uses floats).
 */
class Money
{
    /**
     * Maximum single fee structure line, override, concession, or late fee amount (₹10,00,000.00 = 10 lakh rupees).
     */
    public const int MAX_LINE_PAISE = 100_000_000;

    /**
     * Words for numbers 0 through 19.
     *
     * @var array<int, string>
     */
    private const array ONES = [
        0 => 'Zero',
        1 => 'One',
        2 => 'Two',
        3 => 'Three',
        4 => 'Four',
        5 => 'Five',
        6 => 'Six',
        7 => 'Seven',
        8 => 'Eight',
        9 => 'Nine',
        10 => 'Ten',
        11 => 'Eleven',
        12 => 'Twelve',
        13 => 'Thirteen',
        14 => 'Fourteen',
        15 => 'Fifteen',
        16 => 'Sixteen',
        17 => 'Seventeen',
        18 => 'Eighteen',
        19 => 'Nineteen',
    ];

    /**
     * Words for multiples of ten from 20 through 90.
     *
     * @var array<int, string>
     */
    private const array TENS = [
        20 => 'Twenty',
        30 => 'Thirty',
        40 => 'Forty',
        50 => 'Fifty',
        60 => 'Sixty',
        70 => 'Seventy',
        80 => 'Eighty',
        90 => 'Ninety',
    ];

    /**
     * Parse a decimal Rupee string (e.g. "12,500.50" or "12500.5") into integer paise without using floats.
     *
     * @throws InvalidArgumentException When input is negative, malformed, non-numeric, formula-prefixed, or has > 2 decimals.
     */
    public static function toPaise(string $input): int
    {
        $trimmed = trim($input);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Amount cannot be empty.');
        }

        $parts = explode('.', $trimmed);

        if (count($parts) > 2) {
            throw new InvalidArgumentException('Amount may contain at most one decimal point.');
        }

        $rupeesRaw = $parts[0];

        if (preg_match('/^(?:\d+|\d{1,2}(?:,\d{2})*,\d{3}|\d{1,3}(?:,\d{3})+)$/', $rupeesRaw) !== 1) {
            throw new InvalidArgumentException('Amount must be a non-negative rupee number.');
        }

        $paiseStr = '00';

        if (count($parts) === 2) {
            $paiseRaw = $parts[1];

            if (preg_match('/^\d{1,2}$/', $paiseRaw) !== 1) {
                throw new InvalidArgumentException('Amount may have at most 2 decimal places.');
            }

            $paiseStr = str_pad($paiseRaw, 2, '0', STR_PAD_RIGHT);
        }

        $rupeesDigits = ltrim(str_replace(',', '', $rupeesRaw), '0');
        $rupeesDigits = $rupeesDigits === '' ? '0' : $rupeesDigits;

        // Keep integer multiplication within 64-bit signed integer limits without overflow or float coercion.
        if (strlen($rupeesDigits) > 16) {
            throw new InvalidArgumentException('Amount exceeds the maximum supported value.');
        }

        return ((int) $rupeesDigits * 100) + (int) $paiseStr;
    }

    /**
     * Format integer paise with the ₹ symbol and Indian digit grouping (e.g. ₹1,25,000.00).
     */
    public static function format(int $paise): string
    {
        if ($paise === PHP_INT_MIN) {
            throw new InvalidArgumentException('Cannot format PHP_INT_MIN paise.');
        }

        $sign = $paise < 0 ? '-' : '';
        $absPaise = $paise < 0 ? -$paise : $paise;

        $rupees = intdiv($absPaise, 100);
        $remPaise = $absPaise % 100;

        $rupeeDigits = (string) $rupees;

        if (strlen($rupeeDigits) <= 3) {
            $grouped = $rupeeDigits;
        } else {
            $lastThree = substr($rupeeDigits, -3);
            $leading = substr($rupeeDigits, 0, -3);
            $groupedLeading = strrev(implode(',', str_split(strrev($leading), 2)));
            $grouped = $groupedLeading.','.$lastThree;
        }

        return $sign.'₹'.$grouped.'.'.str_pad((string) $remPaise, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Format integer paise as a plain editable decimal string without currency symbols or grouping commas.
     */
    public static function toRupeeInput(int $paise): string
    {
        if ($paise < 0) {
            throw new InvalidArgumentException('Input amount cannot be negative.');
        }

        $rupees = intdiv($paise, 100);
        $remPaise = $paise % 100;

        if ($remPaise === 0) {
            return (string) $rupees;
        }

        return $rupees.'.'.str_pad((string) $remPaise, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Convert non-negative integer paise to formal Indian English receipt words up to Crores and beyond.
     *
     * @throws InvalidArgumentException When paise is negative.
     */
    public static function inWords(int $paise): string
    {
        if ($paise < 0) {
            throw new InvalidArgumentException('Amount in words cannot be negative.');
        }

        if ($paise === 0) {
            return 'Rupees Zero Only';
        }

        $rupees = intdiv($paise, 100);
        $remPaise = $paise % 100;

        $rupeeWords = $rupees === 0
            ? 'Zero'
            : self::indianIntegerToWords($rupees);

        if ($remPaise === 0) {
            return "Rupees {$rupeeWords} Only";
        }

        $paiseWords = self::twoDigitWords($remPaise);
        $paiseUnit = $remPaise === 1 ? 'Paisa' : 'Paise';

        return "Rupees {$rupeeWords} and {$paiseWords} {$paiseUnit} Only";
    }

    /**
     * Convert a positive integer using Indian numbering groups (Crore, Lakh, Thousand, Hundred).
     */
    private static function indianIntegerToWords(int $number): string
    {
        $parts = [];

        if ($number >= 10_000_000) {
            $crores = intdiv($number, 10_000_000);
            $parts[] = self::indianIntegerToWords($crores).' Crore';
            $number %= 10_000_000;
        }

        if ($number >= 100_000) {
            $lakhs = intdiv($number, 100_000);
            $parts[] = self::twoDigitWords($lakhs).' Lakh';
            $number %= 100_000;
        }

        if ($number >= 1_000) {
            $thousands = intdiv($number, 1_000);
            $parts[] = self::twoDigitWords($thousands).' Thousand';
            $number %= 1_000;
        }

        if ($number >= 100) {
            $hundreds = intdiv($number, 100);
            $parts[] = self::ONES[$hundreds].' Hundred';
            $number %= 100;
        }

        if ($number > 0) {
            $parts[] = self::twoDigitWords($number);
        }

        return implode(' ', $parts);
    }

    /**
     * Convert an integer between 1 and 99 into hyphenated English words.
     */
    private static function twoDigitWords(int $number): string
    {
        if ($number < 20) {
            return self::ONES[$number];
        }

        $tens = intdiv($number, 10) * 10;
        $ones = $number % 10;

        return $ones === 0
            ? self::TENS[$tens]
            : self::TENS[$tens].'-'.self::ONES[$ones];
    }
}
