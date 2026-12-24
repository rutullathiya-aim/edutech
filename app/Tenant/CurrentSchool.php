<?php

namespace App\Tenant;

use App\Exceptions\NoCurrentSchoolException;
use App\Models\School;
use Closure;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CurrentSchool
{
    private const string CONTEXT_KEY = 'tenant_school';

    private const string CONTEXT_ID_KEY = 'tenant_school_id';

    private function __construct() {}

    /**
     * Set the current school tenant.
     *
     * @throws InvalidArgumentException
     */
    public static function set(School $school): void
    {
        Context::addHidden(self::contextPayload($school));
    }

    /**
     * Run a callback with the given school temporarily set as current, restoring the prior tenant context afterward.
     *
     * Note: this only swaps CurrentSchool context; callers checking roles or permissions must also scope Spatie's team ID and clear cached user relations.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws InvalidArgumentException
     */
    public static function runFor(School $school, Closure $callback): mixed
    {
        return self::scopeWith(self::contextPayload($school), $callback);
    }

    /**
     * Run a callback without any current school tenant set, restoring any prior tenant context afterward.
     *
     * Note: this only clears CurrentSchool context; callers checking roles or permissions must also scope Spatie's team ID and clear cached user relations.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function runWithout(Closure $callback): mixed
    {
        return self::scopeWith(null, $callback);
    }

    /**
     * Drop the serialized School model when dehydrating context for queued jobs.
     *
     * Queued jobs inherit only the school ULID and lazily resolve the School model only if needed.
     */
    public static function dehydrate(ContextRepository $context): void
    {
        $context->forgetHidden(self::CONTEXT_KEY);
    }

    /**
     * Get the current school tenant instance, excluding soft-deleted schools.
     *
     * Callers requiring an active subscription or status must still check {@see School::isActive()} inside a lock,
     * because lazy queue hydration only guarantees the school row is non-deleted.
     */
    public static function get(): ?School
    {
        $id = self::id();

        if ($id === null) {
            if (Context::hasHidden(self::CONTEXT_KEY) || Context::hasHidden(self::CONTEXT_ID_KEY)) {
                self::forget();
            }

            return null;
        }

        $school = Context::getHidden(self::CONTEXT_KEY);

        if ($school instanceof School && $school->getKey() === $id && ! $school->trashed()) {
            return $school;
        }

        $resolved = School::query()->find($id);

        if (! $resolved instanceof School) {
            self::forget();

            return null;
        }

        Context::addHidden(self::CONTEXT_KEY, $resolved);

        return $resolved;
    }

    /**
     * Get the current school tenant instance or throw if none is set.
     *
     * @throws NoCurrentSchoolException
     */
    public static function getOrFail(): School
    {
        return self::get() ?? throw new NoCurrentSchoolException;
    }

    /**
     * Get the ID of the current school tenant.
     */
    public static function id(): ?string
    {
        $id = Context::getHidden(self::CONTEXT_ID_KEY);

        return is_string($id) && Str::isUlid($id) ? $id : null;
    }

    /**
     * Get the ID of the current school tenant or throw if none is set.
     *
     * @throws NoCurrentSchoolException
     */
    public static function idOrFail(): string
    {
        return self::id() ?? throw new NoCurrentSchoolException;
    }

    /**
     * Determine if a current school tenant is set.
     */
    public static function check(): bool
    {
        return self::id() !== null;
    }

    /**
     * Clear the current school tenant from context.
     */
    public static function forget(): void
    {
        Context::forgetHidden([
            self::CONTEXT_KEY,
            self::CONTEXT_ID_KEY,
        ]);
    }

    /**
     * Execute a callback with only the tenant context keys replaced or cleared, leaving other Context keys intact.
     *
     * @template TReturn
     *
     * @param  array{tenant_school: School, tenant_school_id: string}|null  $payload
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private static function scopeWith(?array $payload, Closure $callback): mixed
    {
        $tenantKeys = [self::CONTEXT_KEY, self::CONTEXT_ID_KEY];
        $previous = Context::onlyHidden($tenantKeys);

        if ($payload !== null) {
            Context::addHidden($payload);
        } else {
            self::forget();
        }

        try {
            return $callback();
        } finally {
            if ($previous !== []) {
                Context::addHidden($previous);
            }

            $keysToForget = array_values(array_diff($tenantKeys, array_keys($previous)));

            if ($keysToForget !== []) {
                Context::forgetHidden($keysToForget);
            }
        }
    }

    /**
     * Build the hidden context payload after verifying the school has a persisted non-deleted identifier.
     *
     * @return array{tenant_school: School, tenant_school_id: string}
     *
     * @throws InvalidArgumentException
     */
    private static function contextPayload(School $school): array
    {
        $schoolId = $school->getKey();

        if (! $school->exists || ! is_string($schoolId) || ! Str::isUlid($schoolId)) {
            throw new InvalidArgumentException('Cannot set an unsaved school as the current tenant.');
        }

        if ($school->trashed()) {
            throw new InvalidArgumentException('Cannot set a deleted school as the current tenant.');
        }

        return [
            self::CONTEXT_KEY => $school,
            self::CONTEXT_ID_KEY => $schoolId,
        ];
    }
}
