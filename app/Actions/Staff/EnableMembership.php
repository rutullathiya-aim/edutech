<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Actions\Staff\Concerns\InteractsWithStaffMemberships;
use App\Models\Membership;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

class EnableMembership
{
    use InteractsWithStaffActions, InteractsWithStaffMemberships;

    /**
     * Re-enable a disabled staff membership, preserving its existing roles and logging an audit entry.
     *
     * @throws ModelNotFoundException<Membership>
     */
    public function handle(User $actor, Membership $membership): Membership
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureMembershipBelongsToSchool($membership, $school);

        Gate::forUser($actor)->authorize('update', $membership);

        return $this->transactionWithBackoff(function () use ($school, $actor, $membership): Membership {
            $lockedMembership = $this->lockAndAuthorizeMembership($actor, $membership, $school);

            if ($lockedMembership->isActive()) {
                return $lockedMembership;
            }

            $this->withoutModelLogging($lockedMembership, static function () use ($lockedMembership): void {
                $lockedMembership->activate();
            });

            activity('staff')
                ->causedBy($actor)
                ->performedOn($lockedMembership)
                ->event('membership_enabled')
                ->withProperties([
                    'membership_id' => $lockedMembership->id,
                    'target_user_id' => $lockedMembership->user_id,
                    'role' => $lockedMembership->staffRole()?->value,
                    'actor_id' => $actor->id,
                ])
                ->log('Staff membership re-enabled');

            return $lockedMembership;
        });
    }
}
