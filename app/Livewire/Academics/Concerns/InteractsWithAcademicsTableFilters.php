<?php

namespace App\Livewire\Academics\Concerns;

/**
 * Shared search clamping and normalization for Academics table tabs.
 */
trait InteractsWithAcademicsTableFilters
{
    private const int MAX_SEARCH_LENGTH = 100;

    /**
     * Bound client-supplied search input cleanly to a safe maximum length.
     */
    protected function clampSearch(mixed $value): string
    {
        return is_string($value) ? mb_substr($value, 0, self::MAX_SEARCH_LENGTH) : '';
    }

    /**
     * Normalize any client-supplied search value safely to a bounded lowercase trimmed string.
     */
    protected function normalizedSearch(): string
    {
        return mb_strtolower(trim($this->clampSearch($this->search)));
    }
}
