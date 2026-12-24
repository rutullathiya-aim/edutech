<?php

namespace App\Livewire\Students\Concerns;

use App\Models\Guardian;

trait DescribesGuardianDetachWarnings
{
    /**
     * Build a detach warning when removing a guardian from their sole student in this school will unlink portal access or revoke an open invitation.
     *
     * Reads the `school_students_count` and `open_invitations_count` aggregates loaded with the guardian.
     */
    private function guardianDetachWarning(Guardian $guardian): ?string
    {
        if ((int) ($guardian->getAttribute('school_students_count') ?? 0) !== 1) {
            return null;
        }

        $hasPortalAccount = $guardian->user_id !== null;
        $hasOpenInvitation = (int) ($guardian->getAttribute('open_invitations_count') ?? 0) > 0;

        if ($hasPortalAccount && $hasOpenInvitation) {
            return __('Only linked student in this school: removing this guardian will unlink their parent portal account and revoke their pending invitation.');
        }

        if ($hasPortalAccount) {
            return __('Only linked student in this school: removing this guardian will unlink their parent portal account.');
        }

        if ($hasOpenInvitation) {
            return __('Only linked student in this school: removing this guardian will revoke their pending portal invitation.');
        }

        return null;
    }
}
