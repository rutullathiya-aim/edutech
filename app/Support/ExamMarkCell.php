<?php

namespace App\Support;

use App\Enums\ExamMarkStatus;

/**
 * Reads and writes one cell of the marks grid: blank, "AB" for absent, "EX" for exempt, or marks such as "45.5".
 *
 * A cell's canonical form drops trailing zeros, so "45.50" and "45.5" are the same cell. The grid's script mirrors
 * normalize() to show unsaved and invalid cells while typing.
 */
class ExamMarkCell
{
    /**
     * A cell with no mark saved.
     */
    public const string BLANK = '';

    /**
     * The code typed and shown for an absent student.
     */
    public const string ABSENT = 'AB';

    /**
     * The code typed and shown for an exempt student.
     */
    public const string EXEMPT = 'EX';

    /**
     * The longest input a cell accepts, so oversized payloads are rejected before parsing.
     */
    public const int MAX_INPUT_LENGTH = 10;

    /**
     * Marks: up to four digits with up to two decimal places, such as "72", "72.5", "72." or ".5".
     */
    private const string MARKS_PATTERN = '/^(?:\d{1,4}(?:\.\d{0,2})?|\.\d{1,2})$/';

    /**
     * Get the canonical cell for a saved mark.
     */
    public static function fromStored(ExamMarkStatus $status, ?string $marks): string
    {
        return match ($status) {
            ExamMarkStatus::Absent => self::ABSENT,
            ExamMarkStatus::Exempt => self::EXEMPT,
            ExamMarkStatus::Present => CompactDecimal::format($marks ?? '0'),
        };
    }

    /**
     * Read typed input as a canonical cell, or null when it is not blank, AB, EX, or marks with at most two decimals.
     */
    public static function normalize(mixed $input): ?string
    {
        if ($input === null) {
            return self::BLANK;
        }

        if (is_int($input)) {
            $input = (string) $input;
        }

        if (! is_string($input) || mb_strlen($input) > self::MAX_INPUT_LENGTH) {
            return null;
        }

        $value = strtoupper(trim($input));

        if ($value === self::BLANK || $value === self::ABSENT || $value === self::EXEMPT) {
            return $value;
        }

        if (preg_match(self::MARKS_PATTERN, $value) !== 1) {
            return null;
        }

        return CompactDecimal::format($value);
    }

    /**
     * Get the status a canonical cell saves, or null for a blank cell.
     */
    public static function status(string $cell): ?ExamMarkStatus
    {
        return match ($cell) {
            self::BLANK => null,
            self::ABSENT => ExamMarkStatus::Absent,
            self::EXEMPT => ExamMarkStatus::Exempt,
            default => ExamMarkStatus::Present,
        };
    }

    /**
     * Get the marks a canonical cell saves with two decimal places, or null when it holds no marks.
     */
    public static function marks(string $cell): ?string
    {
        return self::status($cell) === ExamMarkStatus::Present
            ? number_format((float) $cell, 2, '.', '')
            : null;
    }

    /**
     * Get the cell as people read it in messages and the change history, naming a blank cell.
     */
    public static function describe(string $cell): string
    {
        return $cell === self::BLANK ? __('blank') : $cell;
    }
}
