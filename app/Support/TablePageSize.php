<?php

namespace App\Support;

use App\Models\User;

/**
 * The "rows per page" choices offered on paginated tables.
 */
class TablePageSize
{
    /** @var list<int> */
    public const array OPTIONS = [10, 25, 50, 100];

    /**
     * Keep a page size only when it is one of the offered choices, falling back to the table's default otherwise.
     */
    public static function normalize(mixed $value, int $default): int
    {
        return self::offered($value) ?? $default;
    }

    /**
     * Get the page size when it is one of the offered choices, or null otherwise.
     */
    public static function offered(mixed $value): ?int
    {
        $perPage = is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;

        return in_array($perPage, self::OPTIONS, true) ? $perPage : null;
    }

    /**
     * Pick the page size a table opens with: a size in the link first, then the user's saved choice, then the default.
     *
     * The table's default is never written to the link, so a value equal to it means the link named no size.
     */
    public static function initial(mixed $linkValue, string $table, int $default): int
    {
        $fromLink = self::offered($linkValue);

        if ($fromLink !== null && $fromLink !== $default) {
            return $fromLink;
        }

        $user = auth()->user();

        return ($user instanceof User ? $user->savedTablePageSize($table) : null) ?? $default;
    }

    /**
     * Save a size the user picked from the dropdown as their choice for the table, and return the size to show.
     */
    public static function choose(mixed $value, string $table, int $default): int
    {
        $chosen = self::offered($value);

        if ($chosen === null) {
            return $default;
        }

        $user = auth()->user();

        if ($user instanceof User) {
            $user->rememberTablePageSize($table, $chosen);
        }

        return $chosen;
    }
}
