<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\FeeRefund;
use App\Models\User;

class FeeRefundPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view refund vouchers and print them in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view or print a specific refund voucher.
     */
    public function view(User $user, FeeRefund $feeRefund): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $feeRefund->school_id);
    }

    /**
     * Determine whether the user can pay money back to students and issue refund vouchers.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesRefund);
    }

    /**
     * Determine whether the user can cancel a refund voucher recorded by mistake.
     */
    public function cancel(User $user, ?FeeRefund $feeRefund = null): bool
    {
        if ($feeRefund instanceof FeeRefund) {
            return $this->canForSchoolRecord($user, SchoolPermission::FeesRefund, $feeRefund->school_id);
        }

        return $this->canForCurrentSchool($user, SchoolPermission::FeesRefund);
    }
}
