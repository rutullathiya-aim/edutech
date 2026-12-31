<?php

namespace App\Livewire\Concerns;

/**
 * Shared search clamping and normalization for table components with a `$search` property.
 */
trait InteractsWithTableSearch
{
    private const int MAX_SEARCH_LENGTH = 100;

    /**
     * Cut the search input to its maximum length, treating non-strings as empty.
     */
    protected function clampSearch(mixed $value): string
    {
        return is_string($value) ? mb_substr($value, 0, self::MAX_SEARCH_LENGTH) : '';
    }

    /**
     * Get the trimmed, lowercased search term used for querying.
     */
    protected function normalizedSearch(): string
    {
        return mb_strtolower(trim($this->clampSearch($this->search)));
    }
}
