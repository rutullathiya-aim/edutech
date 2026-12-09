<?php

namespace App\Livewire\Dashboards\Concerns;

use App\Enums\SchoolRole;
use App\Models\User;
use App\Tenant\CurrentSchool;

/**
 * Shared role check for the role dashboards.
 */
trait AuthorizesDashboardRole
{
    /**
     * Refuse with a 403 unless the signed-in user holds one of the given roles in the current school.
     *
     * Call it from boot(), which runs on the first render and on every later update, so a role
     * removed while the page is open is refused on the next request.
     */
    protected function ensureUserHoldsRole(SchoolRole ...$allowedRoles): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        $holdsAllowedRole = collect($user->rolesForSchool(CurrentSchool::idOrFail()))
            ->contains(fn (SchoolRole $role): bool => in_array($role, $allowedRoles, true));

        if (! $holdsAllowedRole) {
            abort(403);
        }
    }
}
