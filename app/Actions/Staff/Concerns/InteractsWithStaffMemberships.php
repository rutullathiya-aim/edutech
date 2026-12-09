<?php

namespace App\Actions\Staff\Concerns;

use App\Concerns\InteractsWithTenantActions;
use App\Enums\SchoolRole;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

trait InteractsWithStaffMemberships
{
    use InteractsWithTenantActions;

    /**
     * Fail before locking if the membership belongs to another school tenant.
     *
     * @throws ModelNotFoundException<Membership>
     */
    protected function ensureMembershipBelongsToSchool(Membership $membership, School $school): void
    {
        if ($membership->school_id !== $school->id) {
            throw (new ModelNotFoundException)->setModel(Membership::class, [$membership->id]);
        }
    }

    /**
     * Lock the school, actor membership, and target membership in canonical order, then re-authorize.
     *
     * @throws ModelNotFoundException<Membership>
     */
    protected function lockAndAuthorizeMembership(User $actor, Membership $membership, School $school): Membership
    {
        $lockedSchool = $this->lockSchool($school->id);
        $this->ensureActiveMember($actor, $lockedSchool->id);

        $lockedMembership = Membership::query()
            ->where('school_id', $lockedSchool->id)
            ->whereKey($membership->id)
            ->lockForUpdate()
            ->firstOrFail();

        $lockedMembership->loadMissing(['user:id,name,email', 'user.roles']);

        Gate::forUser($actor)->authorize('update', $lockedMembership);

        return $lockedMembership;
    }

    /**
     * Lock remaining active Owner memberships for the school and verify at least one stays active.
     */
    protected function ensureOtherActiveOwnerRemains(School $school, Membership $lockedMembership): void
    {
        $anotherActiveOwnerExists = Membership::query()
            ->where('school_id', $school->id)
            ->active()
            ->whereKeyNot($lockedMembership->id)
            ->withSchoolRole(SchoolRole::Owner, $school->id)
            ->lockForUpdate()
            ->exists();

        if (! $anotherActiveOwnerExists) {
            throw ValidationException::withMessages([
                'membership' => __('A school must always have at least one active Owner.'),
            ]);
        }
    }
}
