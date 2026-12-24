<?php

namespace App\Actions\Invitations\Concerns;

use App\Models\Invitation;
use App\Models\User;

trait LogsInvitationActivity
{
    /**
     * Record a token-free audit entry for a staff invitation lifecycle event.
     *
     * @param  array<string, mixed>  $extraProperties
     */
    protected function logInvitationActivity(
        Invitation $invitation,
        User $actor,
        string $event,
        string $description,
        array $extraProperties = [],
    ): void {
        activity('staff')
            ->causedBy($actor)
            ->performedOn($invitation)
            ->event($event)
            ->withProperties([
                ...$extraProperties,
                'role' => $invitation->role->value,
                'email' => $invitation->maskedEmail(),
                'actor_id' => $actor->id,
            ])
            ->log($description);
    }

    /**
     * Format the resend cooldown error message using the configured cooldown duration.
     */
    protected function resendCooldownMessage(int $cooldownSeconds): string
    {
        return $cooldownSeconds === 60
            ? __('Please wait a minute before resending this invitation.')
            : __('Please wait :seconds seconds before resending this invitation.', ['seconds' => $cooldownSeconds]);
    }
}
