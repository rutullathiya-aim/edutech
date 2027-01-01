<?php

namespace App\Enums;

/**
 * Which screen the invitation acceptance page shows for the pending invitation and the current visitor.
 */
enum InvitationAcceptState: string
{
    case Invalid = 'invalid';
    case CreateAccount = 'create_account';
    case MobileRecovery = 'mobile_recovery';
    case MustLogin = 'must_login';
    case ExistingLoggedIn = 'existing_logged_in';
    case WrongUser = 'wrong_user';
}
