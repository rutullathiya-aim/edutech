<?php

namespace App\Support;

/**
 * Formats marks and percentages without trailing zeros, such as 91.00 as "91" and 45.50 as "45.5".
 */
class CompactDecimal
{
    /**
     * Round to two decimal places and drop trailing zeros and a trailing decimal point.
     */
    public static function format(string|int|float $value): string
    {
        $fixed = number_format((float) $value, 2, '.', '');

        return rtrim(rtrim($fixed, '0'), '.');
    }
}
