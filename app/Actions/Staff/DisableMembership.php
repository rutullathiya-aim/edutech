<?php

namespace App\Actions\Staff;

use App\Actions\Staff\Concerns\InteractsWithStaffActions;
use App\Actions\Staff\Concerns\InteractsWithStaffMemberships;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\User;
use App\Tenant\CurrentSchool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DisableMembership
{
    use InteractsWithStaffActions, InteractsWithStaffMemberships;

    /**
     * Disable an active staff membership without removing roles or touching other schools.
     *
     * @throws ModelNotFoundException<Membership>
     * @throws ValidationException
     */
    public function handle(User $actor, Membership $membership): Membership
    {
        $school = CurrentSchool::getOrFail();

        $this->ensureMembershipBelongsToSchool($membership, $school);

        Gate::forUser($actor)->authorize('update', $membership);

        return $this->transactionWithBackoff(function () use ($school, $actor, $membership): Membership {
            $lockedMembership = $this->lockAndAuthorizeMembership($actor, $membership, $school);

            if (! $lockedMembership->isActive()) {
                return $lockedMembership;
            }

            $targetRole = $lockedMembership->staffRole();

            if ($targetRole === SchoolRole::Owner) {
                $this->ensureOtherActiveOwnerRemains($school, $lockedMembership);
            }

            $this->withoutModelLogging($lockedMembership, static function () use ($lockedMembership): void {
                $lockedMembership->disable();
            });

            activity('staff')
                ->causedBy($actor)
                ->performedOn($lockedMembership)
                ->event('membership_disabled')
                ->withProperties([
                    'membership_id' => $lockedMembership->id,
                    'target_user_id' => $lockedMembership->user_id,
                    'role' => $targetRole?->value,
                    'actor_id' => $actor->id,
                ])
                ->log('Staff membership disabled');

            return $lockedMembership;
        });
    }
}
