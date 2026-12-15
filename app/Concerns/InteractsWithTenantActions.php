<?php

namespace App\Concerns;

use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use PDOException;
use Throwable;

trait InteractsWithTenantActions
{
    /**
     * Maximum number of attempts for tenant write transactions on deadlock/serialization retry.
     */
    protected const int TRANSACTION_ATTEMPTS = 3;

    /**
     * Execute a database transaction with exponential backoff and jitter for deadlock retry.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws Throwable
     */
    protected function transactionWithBackoff(Closure $callback, int $attempts = self::TRANSACTION_ATTEMPTS): mixed
    {
        if ($attempts <= 0) {
            throw new InvalidArgumentException('Attempts must be greater than 0.');
        }

        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (PDOException $exception) {
                $isRetryable = $this->isRetryableDatabaseError($exception);

                if (! $isRetryable || $attempt === $attempts) {
                    throw $exception;
                }

                $lastException = $exception;

                $baseDelay = 50000 * (1 << ($attempt - 1));
                $jitter = random_int(0, 50000);
                usleep($baseDelay + $jitter);
            }
        }

        throw $lastException;
    }

    /**
     * Determine whether an exception represents a retryable database concurrency error.
     */
    private function isRetryableDatabaseError(Throwable $exception): bool
    {
        if ($exception instanceof PDOException && isset($exception->errorInfo[1])) {
            $code = (int) $exception->errorInfo[1];
            if (in_array($code, [1205, 1213], true)) {
                return true;
            }
        }

        if ($exception instanceof QueryException && $exception->getPrevious() instanceof PDOException) {
            $previous = $exception->getPrevious();
            if (isset($previous->errorInfo[1])) {
                $code = (int) $previous->errorInfo[1];
                if (in_array($code, [1205, 1213], true)) {
                    return true;
                }
            }
        }

        $sqlState = $exception->getCode();
        if (is_string($sqlState) && $sqlState === '40001') {
            return true;
        }

        return false;
    }

    /**
     * Lock the school row to serialize tenant-level writes cleanly under concurrency, and verify active status when required.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<School>
     */
    protected function lockSchool(string $schoolId, bool $requireActive = true): School
    {
        $school = School::query()
            ->whereKey($schoolId)
            ->lockForUpdate()
            ->firstOrFail();

        if ($requireActive && ! $school->isActive()) {
            throw new AuthorizationException(__('School is currently unavailable.'));
        }

        return $school;
    }

    /**
     * Lock and verify the actor's active school membership and clear cached Spatie permission relations.
     *
     * @throws AuthorizationException
     */
    protected function ensureActiveMember(User $actor, string $schoolId): Membership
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

        return $membership;
    }

    /**
     * Authorize an ability for the actor scoped to the given school without leaking Spatie's team context.
     *
     * @throws AuthorizationException
     */
    protected function authorizeForSchool(User $actor, string $schoolId, string $ability, mixed $arguments): void
    {
        if (getPermissionsTeamId() === $schoolId) {
            Gate::forUser($actor)->authorize($ability, $arguments);

            return;
        }

        $previousTeamId = getPermissionsTeamId();
        $actor->unsetRelation('roles')->unsetRelation('permissions');
        setPermissionsTeamId($schoolId);

        try {
            Gate::forUser($actor)->authorize($ability, $arguments);
        } finally {
            setPermissionsTeamId($previousTeamId);
            $actor->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    /**
     * Verify active membership inside the lock and re-run policy authorization against fresh permissions.
     *
     * @throws AuthorizationException
     */
    protected function authorizeLockedActor(User $actor, string $schoolId, string $ability, mixed $arguments): Membership
    {
        $membership = $this->ensureActiveMember($actor, $schoolId);

        $this->authorizeForSchool($actor, $schoolId, $ability, $arguments);

        return $membership;
    }
}
