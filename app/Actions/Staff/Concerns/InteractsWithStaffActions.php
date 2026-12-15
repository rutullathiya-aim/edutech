<?php

namespace App\Actions\Staff\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Models\Membership;
use App\Models\Scopes\SchoolScope;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Shared locking and membership transition helpers for staff actions.
 *
 * Lock order: school -> membership(s). Take the initial school (and target membership) locks before the first
 * plain read: on MySQL the first plain read in a transaction fixes the snapshot that later plain reads see,
 * so reading earlier would hide rows other transactions committed while this one waited for a lock. Later
 * locking reads after plain reads remain safe because locking reads always inspect the latest committed rows.
 */
trait InteractsWithStaffActions
{
    use InteractsWithTenantActions;

    /**
     * Lock one of the school's memberships for update.
     *
     * @throws ModelNotFoundException<Membership>
     */
    protected function lockMembership(string $schoolId, string $membershipId): Membership
    {
        return Membership::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->where('school_id', $schoolId)
            ->whereKey($membershipId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Run a callback with automatic activity logging suppressed on the given model while preserving prior state.
     *
     * @param  Closure(): void  $callback
     */
    protected function withoutModelLogging(Membership $membership, Closure $callback): void
    {
        $wasLoggingEnabled = $membership->enableLoggingModelsEvents;
        $membership->disableLogging();

        try {
            $callback();
        } finally {
            if ($wasLoggingEnabled) {
                $membership->enableLogging();
            }
        }
    }
}
