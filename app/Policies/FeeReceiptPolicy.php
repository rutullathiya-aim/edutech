<?php

namespace App\Policies;

use App\Concerns\AuthorizesSchoolPermissions;
use App\Enums\SchoolPermission;
use App\Models\FeeReceipt;
use App\Models\User;

class FeeReceiptPolicy
{
    use AuthorizesSchoolPermissions;

    /**
     * Determine whether the user can view fee receipts and print them in the current school.
     */
    public function viewAny(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesView);
    }

    /**
     * Determine whether the user can view or print a specific fee receipt.
     */
    public function view(User $user, FeeReceipt $feeReceipt): bool
    {
        return $this->canForSchoolRecord($user, SchoolPermission::FeesView, $feeReceipt->school_id);
    }

    /**
     * Determine whether the user can collect fee payments and issue receipts.
     */
    public function create(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesCollect);
    }

    /**
     * Determine whether the user can cancel fee receipts in the school or a specific receipt.
     */
    public function cancel(User $user, ?FeeReceipt $feeReceipt = null): bool
    {
        if ($feeReceipt instanceof FeeReceipt) {
            return $this->canForSchoolRecord($user, SchoolPermission::FeesCancel, $feeReceipt->school_id);
        }

        return $this->canForCurrentSchool($user, SchoolPermission::FeesCancel);
    }

    /**
     * Determine whether the user may backdate fee receipts beyond the 7-day counter limit.
     */
    public function backdatePayment(User $user): bool
    {
        return $this->canForCurrentSchool($user, SchoolPermission::FeesManage);
    }
}
