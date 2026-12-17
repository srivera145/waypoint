<?php

namespace Keel\Core;

class Auth
{
    private static ?int $resolvedUserId = null;

    public static function setUserId(?int $userId): void
    {
        self::$resolvedUserId = $userId;
    }

    public static function id(): ?int
    {
        if (self::$resolvedUserId !== null) {
            return self::$resolvedUserId;
        }

        $sessionUserId = Session::get('user_id');

        return $sessionUserId ? (int) $sessionUserId : null;
    }

    public static function check(): bool
    {
        return self::id() !== null;
    }

    /**
     * Starts a fresh session for $user (a users row): a new session id, and what every request
     * reads from it. session_epoch is the user's at sign-in; "Sign out everywhere" raises the
     * user's, which ends every session made before it (AuthMiddleware compares the two).
     */
    public static function login(array $user): void
    {
        Session::regenerate();
        Session::put('user_id', (int) $user['id']);
        Session::put('user_email', $user['email'] ?? null);
        Session::put('organization_id', $user['organization_id'] ?? null);
        Session::put('theme_preference', $user['theme_preference'] ?? null);
        Session::put('session_epoch', (int) ($user['session_epoch'] ?? 0));
        self::$resolvedUserId = null;
    }
}
