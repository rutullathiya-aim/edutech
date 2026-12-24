<?php

namespace App\Livewire\Academics\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared search-clamping and collection update-ability helpers for Academics table tabs.
 */
trait InteractsWithAcademicsTableFilters
{
    private const int MAX_SEARCH_LENGTH = 100;

    /**
     * Determine whether the current user can update any eligible model in the given collection.
     *
     * Stops at the first authorized item rather than checking every row unnecessarily.
     *
     * @template TModel of Model
     *
     * @param  Collection<int, TModel>  $records
     * @param  (Closure(TModel): bool)|null  $eligible
     */
    protected function canUpdateInCollection(Collection $records, ?Closure $eligible = null): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        foreach ($records as $record) {
            if ($eligible !== null && ! $eligible($record)) {
                continue;
            }

            if ($user->can('update', $record)) {
                return true;
            }
        }

        return false;
    }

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
