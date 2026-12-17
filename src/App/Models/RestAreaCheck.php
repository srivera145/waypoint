<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * Which direction of travel a rest area serves (rest_area_checks): one row per check, kept as a
 * cache for later routes the same way and as the record of what was left out and why.
 */
class RestAreaCheck
{
    public const SERVES = 'serves';
    public const OTHER_WAY = 'other_way';
    public const UNKNOWN = 'unknown';

    public const RESULTS = [self::SERVES, self::OTHER_WAY, self::UNKNOWN];

    /**
     * The latest check of $placeId for a heading within $withinDeg of $heading, no older than
     * $maxAgeDays, or null.
     */
    public static function recent(int $placeId, float $heading, float $withinDeg, int $maxAgeDays): ?array
    {
        $statement = Database::connection()->prepare(
            'SELECT * FROM rest_area_checks WHERE place_id = ? AND checked_at >= UTC_TIMESTAMP() - INTERVAL ? DAY ORDER BY checked_at DESC, id DESC LIMIT 20'
        );
        $statement->execute([$placeId, $maxAgeDays]);

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (self::angle((float) $row['heading'], $heading) <= $withinDeg) {
                return self::hydrate($row);
            }
        }

        return null;
    }

    /** @param array{place_id: int, heading: float, result: string, reason: string, detour_m: ?float, backtrack_m: ?float, name_direction: ?string} $check */
    public static function record(array $check): void
    {
        Database::connection()->prepare(
            'INSERT INTO rest_area_checks (place_id, heading, result, reason, detour_m, backtrack_m, name_direction, checked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        )->execute([
            $check['place_id'],
            ((int) round($check['heading'])) % 360,
            $check['result'],
            mb_substr($check['reason'], 0, 160),
            $check['detour_m'] === null ? null : (int) round($check['detour_m']),
            $check['backtrack_m'] === null ? null : (int) round($check['backtrack_m']),
            $check['name_direction'],
        ]);
    }

    /** How many checks gave each result since $since (UTC), for reviewing what gets dropped. */
    public static function countsSince(string $since): array
    {
        $statement = Database::connection()->prepare('SELECT result, COUNT(*) AS n FROM rest_area_checks WHERE checked_at >= ? GROUP BY result');
        $statement->execute([$since]);
        $counts = array_fill_keys(self::RESULTS, 0);

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[$row['result']] = (int) $row['n'];
        }

        return $counts;
    }

    /** Degrees between two headings, 0 to 180. */
    public static function angle(float $a, float $b): float
    {
        $difference = fmod(abs($a - $b), 360.0);

        return $difference > 180 ? 360 - $difference : $difference;
    }

    private static function hydrate(array $row): array
    {
        return [
            'place_id' => (int) $row['place_id'],
            'heading' => (float) $row['heading'],
            'result' => (string) $row['result'],
            'reason' => (string) $row['reason'],
            'detour_m' => $row['detour_m'] === null ? null : (float) $row['detour_m'],
            'backtrack_m' => $row['backtrack_m'] === null ? null : (float) $row['backtrack_m'],
            'name_direction' => $row['name_direction'],
            'checked_at' => (string) $row['checked_at'],
            'cached' => true,
        ];
    }
}
