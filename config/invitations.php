<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Invitation Expiry Days
    |--------------------------------------------------------------------------
    |
    | The default number of days before an invitation expires.
    |
    */
    'expiry_days' => 7,

    /*
    |--------------------------------------------------------------------------
    | Daily Invitation Limits Per School
    |--------------------------------------------------------------------------
    |
    | Maximum number of new invitations a school may send per calendar day.
    | Staff invitations use `staff_daily_limit` so bulk parent onboarding days
    | never block urgent staff invitations.
    |
    */
    'daily_limit' => 50,
    'staff_daily_limit' => 50,

    /*
    |--------------------------------------------------------------------------
    | Daily Outbound Staff Email Cap Per School
    |--------------------------------------------------------------------------
    |
    | Maximum combined number of staff invitation emails (creates + resends)
    | a school may dispatch per calendar day in IST to limit resend amplification.
    |
    */
    'staff_daily_send_limit' => 150,

    /*
    |--------------------------------------------------------------------------
    | Per-Invitation & Per-Recipient Abuse Caps
    |--------------------------------------------------------------------------
    |
    | Bounds resend amplification against a single invitation or inbox even if
    | an Admin account is compromised or revokes and re-invites repeatedly.
    |
    */
    'max_resends_per_invitation' => 4,
    'per_recipient_daily_limit' => 5,
    'platform_recipient_daily_limit' => 10,

    /*
    |--------------------------------------------------------------------------
    | Resend Cooldown
    |--------------------------------------------------------------------------
    |
    | Minimum wait in seconds between resending the same invitation.
    |
    */
    'resend_cooldown_seconds' => 60,
];
