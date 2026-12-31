<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\ConcessionType;
use App\Models\User;

class ConcessionTypePolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view concession types in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view a specific concession type.
     */
    public function view(User $user, ConcessionType $concessionType): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $concessionType->school_id);
    }

    /**
     * Determine whether the user can create concession types.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesManage);
    }

    /**
     * Determine whether the user can update a concession type.
     */
    public function update(User $user, ConcessionType $concessionType): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $concessionType->school_id);
    }

    /**
     * Determine whether the user can delete a concession type.
     */
    public function delete(User $user, ConcessionType $concessionType): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesManage, $concessionType->school_id);
    }
}
