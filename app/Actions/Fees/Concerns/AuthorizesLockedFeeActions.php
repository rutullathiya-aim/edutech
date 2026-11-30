<?php

namespace App\Actions\Fees\Concerns;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

trait AuthorizesLockedFeeActions
{
    /**
     * Lock the actor's school membership and re-run policy authorization after row locks are held.
     */
    protected function authorizeLockedActor(User $actor, string $schoolId, string $ability, mixed $arguments): void
    {
        $membership = Membership::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $actor->id)
            ->lockForUpdate()
            ->first();

        if (! $membership instanceof Membership || ! $membership->isActive()) {
            throw new AuthorizationException(__('Your school membership is not active.'));
        }

        $actor->unsetRelation('roles')->unsetRelation('permissions');

        Gate::forUser($actor)->authorize($ability, $arguments);
    }
}
