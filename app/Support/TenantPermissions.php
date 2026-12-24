<?php

namespace App\Support;

use App\Models\User;
use Closure;

/**
 * Safely executes callbacks inside a school's Spatie Permissions team context,
 * always restoring the previous team ID and clearing cached relations on passed users.
 */
final class TenantPermissions
{
    private function __construct() {}

    /**
     * Run a callback under the given school's Spatie team ID without touching model relations.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function runForTeamId(string $schoolId, Closure $callback): mixed
    {
        $previousTeamId = getPermissionsTeamId();
        $switchedTeam = $previousTeamId !== $schoolId;

        if ($switchedTeam) {
            setPermissionsTeamId($schoolId);
        }

        try {
            return $callback();
        } finally {
            if ($switchedTeam) {
                setPermissionsTeamId($previousTeamId);
            }
        }
    }

    /**
     * Run a callback under the given school's Spatie team ID and clear cached role/permission
     * relations on the supplied users when switching teams (or unconditionally when requested).
     *
     * @template TReturn
     *
     * @param  list<User|null>  $users
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function runForSchool(
        string $schoolId,
        array $users,
        Closure $callback,
        bool $alwaysClearRelations = false,
    ): mixed {
        $previousTeamId = getPermissionsTeamId();
        $switchedTeam = $previousTeamId !== $schoolId;

        if ($switchedTeam || $alwaysClearRelations) {
            self::clearCachedRelations($users);
        }

        if ($switchedTeam) {
            setPermissionsTeamId($schoolId);
        }

        try {
            return $callback();
        } finally {
            if ($switchedTeam) {
                setPermissionsTeamId($previousTeamId);
            }

            if ($switchedTeam || $alwaysClearRelations) {
                self::clearCachedRelations($users);
            }
        }
    }

    /**
     * Drop cached Spatie role and permission relations from all provided user models.
     *
     * @param  list<User|null>  $users
     */
    public static function clearCachedRelations(array $users): void
    {
        foreach ($users as $user) {
            if ($user instanceof User) {
                $user->unsetRelation('roles')->unsetRelation('permissions');
            }
        }
    }
}
