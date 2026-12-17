<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * Short-lived answers from outside data providers (database/migrations/021). A row with a
 * user belongs to that user and is only ever read back for them; a row without one is public
 * data (NWS forecasts) shared by everyone.
 */
class ProviderCache
{
    /** The cached payload, or null when there is none or it has expired. */
    public static function get(string $key, ?int $userId = null): ?array
    {
        $statement = Database::connection()->prepare(
            'SELECT payload FROM provider_cache WHERE cache_key = ? AND user_id <=> ? AND expires_at > NOW() LIMIT 1'
        );
        $statement->execute([self::hash($key, $userId), $userId]);
        $payload = $statement->fetchColumn();

        if ($payload === false) {
            return null;
        }

        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) ? $decoded : null;
    }

    public static function put(string $key, array $payload, int $ttlSeconds, ?int $userId = null): void
    {
        if ($ttlSeconds <= 0) {
            return;
        }

        $statement = Database::connection()->prepare(
            'INSERT INTO provider_cache (cache_key, user_id, payload, expires_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . $ttlSeconds . ' SECOND))
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), expires_at = VALUES(expires_at)'
        );
        $statement->execute([self::hash($key, $userId), $userId, json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);

        // Now and then, clear what has expired.
        if (random_int(1, 50) === 1) {
            Database::connection()->exec('DELETE FROM provider_cache WHERE expires_at <= NOW()');
        }
    }

    private static function hash(string $key, ?int $userId): string
    {
        return hash('sha256', ($userId === null ? 'public' : 'user:' . $userId) . '|' . $key);
    }
}
