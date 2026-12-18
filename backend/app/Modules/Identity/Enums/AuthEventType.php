<?php

namespace App\Modules\Identity\Enums;

enum AuthEventType: string
{
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case LoginLockedOut = 'login_locked_out';
    case LoginBlockedInactive = 'login_blocked_inactive';
    case Logout = 'logout';
    case PasswordResetRequested = 'password_reset_requested';
    case PasswordResetCompleted = 'password_reset_completed';
    case PasswordChanged = 'password_changed';
    case SessionsRevoked = 'sessions_revoked';
}
