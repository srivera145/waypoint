<?php

namespace Keel\Core;

/**
 * "Keep me signed in": a sign-in that outlives the PHP session (whose cookie ends with the
 * browser, or with an app's process), for REMEMBER_ME_DAYS days after it was last used.
 *
 * The cookie (keel_remember: Secure, HttpOnly, SameSite=Lax) holds "selector:validator". The
 * selector finds the row; only a SHA-256 of the validator is stored, so a leaked table signs no
 * one in. Each use rotates the validator and renews the expiry. The previous validator is still
 * accepted: within GRACE_SECONDS as it is (requests already on their way with it), and later
 * with a fresh value in reply (the device never got the rotated cookie: a lost response must not
 * sign a phone out, which on the road, offline, it couldn't undo). Once the device uses a newer
 * value, the old one is stale; any stale or unknown value spends the token. Signing out deletes
 * this device's token; signing out everywhere deletes them all (see users.session_epoch for the
 * sessions themselves).
 *
 * Browsers keep Secure cookies only over https or on localhost: on plain-http hosts the cookie
 * is never stored and sign-in lasts only as long as the session, as before.
 */
class RememberMe
{
    public const COOKIE = 'keel_remember';

    /** How long a rotated-out validator is still accepted. */
    public const GRACE_SECONDS = 60;

    /** Cookies set while Response is capturing (the test harness sends no headers). */
    private static array $captured = [];

    public static function days(): int
    {
        return max(1, min(365, (int) Env::get('REMEMBER_ME_DAYS', 30)));
    }

    /** Remembers $userId on this device: a new token, and its cookie. */
    public static function issue(int $userId): void
    {
        $selector = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        $connection = Database::connection();

        $connection->prepare('DELETE FROM remember_tokens WHERE user_id = ? AND expires_at <= NOW()')->execute([$userId]);
        $connection->prepare(
            'INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at, created_at)
             VALUES (?, ?, ?, NOW() + INTERVAL ' . self::days() . ' DAY, NOW())'
        )->execute([$userId, $selector, hash('sha256', $validator)]);

        self::setCookie($selector . ':' . $validator);
    }

    /**
     * The user this request's cookie signs in, or null: no cookie, or one that is expired,
     * unknown or wrong (the cookie is then cleared). A good cookie is rotated.
     */
    public static function resume(): ?int
    {
        $parts = self::cookieParts();

        if ($parts === null) {
            if (isset($_COOKIE[self::COOKIE])) {
                self::clearCookie();
            }
            return null;
        }

        [$selector, $validator] = $parts;
        $connection = Database::connection();
        $select = $connection->prepare(
            'SELECT id, user_id, validator_hash, previous_hash,
                    expires_at > NOW() AS live,
                    rotated_at IS NOT NULL AND rotated_at > NOW() - INTERVAL ' . self::GRACE_SECONDS . ' SECOND AS in_grace
             FROM remember_tokens WHERE selector = ? LIMIT 1'
        );
        $select->execute([$selector]);
        $row = $select->fetch();

        if (!$row) {
            self::clearCookie();
            return null;
        }

        $hash = hash('sha256', $validator);

        if (!(int) $row['live']) {
            $connection->prepare('DELETE FROM remember_tokens WHERE id = ?')->execute([$row['id']]);
            self::clearCookie();
            return null;
        }

        if (hash_equals((string) $row['validator_hash'], $hash)) {
            // Only if no other request rotated it since the SELECT; if one did, this value is now
            // the previous one, inside its grace, and that request's cookie is on its way.
            $next = bin2hex(random_bytes(32));
            $rotate = $connection->prepare(
                'UPDATE remember_tokens
                 SET previous_hash = validator_hash, validator_hash = ?, rotated_at = NOW(), last_used_at = NOW(),
                     expires_at = NOW() + INTERVAL ' . self::days() . ' DAY
                 WHERE id = ? AND validator_hash = ?'
            );
            $rotate->execute([hash('sha256', $next), $row['id'], $row['validator_hash']]);

            if ($rotate->rowCount() === 1) {
                self::setCookie($selector . ':' . $next);
            }

            return (int) $row['user_id'];
        }

        if ($row['previous_hash'] !== null && hash_equals((string) $row['previous_hash'], $hash)) {
            if ((int) $row['in_grace']) {
                // A request that left before the rotation: the newer cookie is already on its way.
                return (int) $row['user_id'];
            }

            // Later than that, the device never got the newer cookie (the response was lost: a
            // cancelled request, a dropped connection). It can't hold anything newer, so it
            // gets a fresh value; the previous one stays as it is until a newer one is used.
            $next = bin2hex(random_bytes(32));
            $reissue = $connection->prepare(
                'UPDATE remember_tokens
                 SET validator_hash = ?, rotated_at = NOW(), last_used_at = NOW(),
                     expires_at = NOW() + INTERVAL ' . self::days() . ' DAY
                 WHERE id = ? AND validator_hash = ?'
            );
            $reissue->execute([hash('sha256', $next), $row['id'], $row['validator_hash']]);

            if ($reissue->rowCount() === 1) {
                self::setCookie($selector . ':' . $next);
            }

            return (int) $row['user_id'];
        }

        // An old or forged value: the token is spent, so whoever holds it can't try again.
        $connection->prepare('DELETE FROM remember_tokens WHERE id = ?')->execute([$row['id']]);
        self::clearCookie();

        return null;
    }

    /** Signing out on this device: its token goes, and its cookie. */
    public static function forget(): void
    {
        $parts = self::cookieParts();

        if ($parts !== null) {
            Database::connection()->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$parts[0]]);
        }

        if (isset($_COOKIE[self::COOKIE])) {
            self::clearCookie();
        }
    }

    /** Signing out everywhere: every token the user has, on every device. */
    public static function forgetAll(int $userId): void
    {
        Database::connection()->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
        self::forget();
    }

    /** Cookies set under the test harness, newest last: ['value' => ..., 'options' => [...]]. */
    public static function capturedCookies(): array
    {
        return self::$captured;
    }

    public static function resetCaptured(): void
    {
        self::$captured = [];
    }

    /** @return ?array{0: string, 1: string} selector and validator, when the cookie is well-formed */
    private static function cookieParts(): ?array
    {
        $raw = $_COOKIE[self::COOKIE] ?? null;

        if (!is_string($raw) || preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $raw, $match) !== 1) {
            return null;
        }

        return [$match[1], $match[2]];
    }

    private static function setCookie(string $value): void
    {
        self::send($value, time() + self::days() * 86400);
        $_COOKIE[self::COOKIE] = $value;
    }

    private static function clearCookie(): void
    {
        self::send('', time() - 3600);
        unset($_COOKIE[self::COOKIE]);
    }

    private static function send(string $value, int $expires): void
    {
        $options = ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];

        if (Response::capturing()) {
            self::$captured[] = ['value' => $value, 'options' => $options];
            return;
        }

        if (!headers_sent()) {
            setcookie(self::COOKIE, $value, $options);
        }
    }
}
