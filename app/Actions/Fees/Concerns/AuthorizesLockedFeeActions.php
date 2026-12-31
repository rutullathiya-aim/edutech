<?php

namespace App\Actions\Fees\Concerns;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Shared post-lock actor verification and locking discipline for fee transactions.
 *
 * Canonical fee lock order across every action:
 *   academic_year (if needed) -> enrollment(s) ordered by id -> fee_charges ordered by id -> receipt_sequence.
 *
 * Always lock parent enrollment rows before fee_charge rows so InnoDB foreign-key shared locks on insert
 * never invert against concurrent fee collection transactions.
 */
trait AuthorizesLockedFeeActions
{
    /**
     * Maximum number of attempts for fee write transactions on MySQL deadlock or lock-wait retry.
     */
    protected const int TRANSACTION_ATTEMPTS = 3;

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

    /**
     * Refuse the write when the version token read at edit time no longer matches the locked record.
     *
     * @throws ValidationException
     */
    protected function ensureExpectedVersion(string $currentVersion, mixed $expectedVersion, string $errorKey, string $staleMessage): void
    {
        if (! is_string($expectedVersion) || $expectedVersion === '') {
            throw ValidationException::withMessages([
                $errorKey => __('A valid version token is required to save this change.'),
            ]);
        }

        if (! hash_equals($currentVersion, $expectedVersion)) {
            throw ValidationException::withMessages([
                $errorKey => $staleMessage,
            ]);
        }
    }
}
