<?php

namespace App\Concerns;

use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Support\TenantPermissions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use LogicException;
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
     * When already inside an outer transaction, the callback runs directly without retrying so
     * the outermost transaction retains ownership of rollback and retry behavior (avoiding
     * corrupted MySQL savepoint retries after deadlock 1213).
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

        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        $detector = new ConcurrencyErrorDetector;
        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (Throwable $exception) {
                if (! $detector->causedByConcurrencyError($exception) || $attempt === $attempts) {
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
     * Lock the school row to serialize low-frequency tenant-wide invariant writes (e.g., Staff,
     * Invitations, last-Owner checks) cleanly under concurrency, and verify active status when required.
     *
     * Canonical repository-wide lock order across modules:
     * `school [tenant-wide invariants only] -> guardian -> academic_year -> section -> invitation -> user -> membership(s) [sorted by id ASC when locking >1] -> staff_profile -> staff_code_sequences -> invitation_send_counters`.
     * Any action that touches both `section` and `membership` MUST follow this order even if it does
     * not acquire `lockSchool()`, preventing deadlocks with `UpdateStaff` and `AssignClassTeacher`.
     *
     * Do NOT reuse this global school lock in high-throughput modules (attendance, fee collection,
     * bulk imports); use dedicated per-module sequence or scope lock rows instead to avoid cross-module contention.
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

        TenantPermissions::clearCachedRelations([$actor]);

        return $membership;
    }

    /**
     * Authorize an ability for the actor scoped to the given school without leaking Spatie's team context.
     *
     * @throws AuthorizationException
     */
    protected function authorizeForSchool(User $actor, string $schoolId, string $ability, mixed $arguments): void
    {
        TenantPermissions::runForSchool(
            $schoolId,
            [$actor],
            static function () use ($actor, $ability, $arguments): void {
                Gate::forUser($actor)->authorize($ability, $arguments);
            },
        );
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

    /**
     * Lock the actor's membership and an optional target user's membership in deterministic `id ASC` order.
     *
     * Prevents lock-order deadlocks when two concurrent requests lock overlapping memberships inside a school.
     *
     * @return array{actor: Membership, target: Membership|null}
     *
     * @throws AuthorizationException
     */
    protected function lockActorAndTargetMemberships(User $actor, string $schoolId, ?string $targetUserId): array
    {
        if ($targetUserId === null || $targetUserId === $actor->id) {
            $actorMembership = $this->ensureActiveMember($actor, $schoolId);

            return [
                'actor' => $actorMembership,
                'target' => $targetUserId === $actor->id ? $actorMembership : null,
            ];
        }

        $lockedMemberships = Membership::query()
            ->where('school_id', $schoolId)
            ->whereIn('user_id', [$actor->id, $targetUserId])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $actorMembership = $lockedMemberships->firstWhere('user_id', $actor->id);

        if (! $actorMembership instanceof Membership || ! $actorMembership->isActive()) {
            throw new AuthorizationException(__('Your school membership is not active.'));
        }

        TenantPermissions::clearCachedRelations([$actor]);

        $targetMembership = $lockedMemberships->firstWhere('user_id', $targetUserId);

        return [
            'actor' => $actorMembership,
            'target' => $targetMembership instanceof Membership ? $targetMembership : null,
        ];
    }

    /**
     * Lock the actor's membership and several target users' memberships together in deterministic `id ASC` order.
     *
     * Use this instead of lockActorAndTargetMemberships() when one write touches many staff members at once.
     *
     * @param  list<string>  $targetUserIds
     * @return array{actor: Membership, targets: SupportCollection<string, Membership>} Targets keyed by user ID; users without a membership are left out.
     *
     * @throws AuthorizationException
     */
    protected function lockActorAndManyTargetMemberships(User $actor, string $schoolId, array $targetUserIds): array
    {
        $lockedMemberships = Membership::query()
            ->where('school_id', $schoolId)
            ->whereIn('user_id', array_values(array_unique([$actor->id, ...$targetUserIds])))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $actorMembership = $lockedMemberships->firstWhere('user_id', $actor->id);

        if (! $actorMembership instanceof Membership || ! $actorMembership->isActive()) {
            throw new AuthorizationException(__('Your school membership is not active.'));
        }

        TenantPermissions::clearCachedRelations([$actor]);

        /** @var SupportCollection<string, Membership> $targets */
        $targets = $lockedMemberships
            ->filter(static fn (Membership $membership): bool => in_array($membership->user_id, $targetUserIds, true))
            ->keyBy('user_id')
            ->toBase();

        return [
            'actor' => $actorMembership,
            'targets' => $targets,
        ];
    }

    /**
     * Run a callback with automatic activity logging suppressed on the given LogsActivity model.
     *
     * @param  Closure(): void  $callback
     */
    protected function withoutModelLogging(Model $model, Closure $callback): void
    {
        if (
            ! property_exists($model, 'enableLoggingModelsEvents')
            || ! method_exists($model, 'disableLogging')
            || ! method_exists($model, 'enableLogging')
        ) {
            throw new LogicException($model::class.' does not use LogsActivity.');
        }

        $wasLoggingEnabled = $model->enableLoggingModelsEvents;
        $model->disableLogging();

        try {
            $callback();
        } finally {
            if ($wasLoggingEnabled) {
                $model->enableLogging();
            }
        }
    }
}
