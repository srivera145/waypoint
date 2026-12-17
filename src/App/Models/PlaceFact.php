<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * Discovery's fun facts (place_facts): written by a model, shared by every user, never presented
 * as verified. Three "that's wrong" flags from different users retire a fact; an expired
 * time-sensitive fact is never said and is retired by the daily job.
 */
class PlaceFact
{
    public const ACTIVE = 'active';
    public const RETIRED = 'retired';
    public const STATUSES = [self::ACTIVE, self::RETIRED];

    public const CATEGORIES = TriviaQuestion::CATEGORIES;

    /** As for trivia: a fact the writer is less sure of than this is never stored. */
    public const MIN_CONFIDENCE = 0.8;

    /** Flags from this many users retire a fact. */
    public const FLAG_LIMIT = 3;

    /** A fact is read aloud while driving: at most this many words. */
    public const MAX_WORDS = 40;

    public static function find(int $id): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM place_facts WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::hydrate($row);
    }

    /**
     * Stores a fact (the same text for the same place is stored once) and returns its id.
     *
     * @param array{place_ref: string, region_key: string, place_name: string, category: string, fact: string, confidence: float, time_sensitive: bool, expires_at: ?string, model: string} $fact
     */
    public static function create(array $fact): int
    {
        $statement = Database::connection()->prepare(
            'INSERT INTO place_facts (place_ref, region_key, place_name, category, fact, confidence, time_sensitive, expires_at, model, fact_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $statement->execute([
            $fact['place_ref'],
            $fact['region_key'],
            mb_substr($fact['place_name'], 0, 200),
            $fact['category'],
            $fact['fact'],
            round((float) $fact['confidence'], 2),
            !empty($fact['time_sensitive']) ? 1 : 0,
            $fact['expires_at'] ?? null,
            $fact['model'],
            self::hash($fact['place_ref'], $fact['fact']),
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Facts that may be said about each place: active, unexpired and sure enough, least used
     * first, and (given a user) none they have heard before.
     *
     * @param list<string> $placeRefs
     * @return array<string, list<array>> place_ref => facts
     */
    public static function sayable(array $placeRefs, ?int $userId = null, int $perPlace = 3): array
    {
        $placeRefs = array_values(array_unique(array_filter($placeRefs)));

        if ($placeRefs === []) {
            return [];
        }

        $heard = $userId === null ? '' : ' AND f.id NOT IN (SELECT fact_id FROM fact_plays WHERE user_id = ?)';
        $statement = Database::connection()->prepare(
            'SELECT f.* FROM place_facts f
             WHERE f.status = ? AND f.confidence >= ? AND (f.expires_at IS NULL OR f.expires_at > UTC_DATE())
               AND f.place_ref IN (' . self::marks($placeRefs) . ')' . $heard . '
             ORDER BY f.times_used ASC, f.id ASC'
        );
        $statement->execute([self::ACTIVE, self::MIN_CONFIDENCE, ...$placeRefs, ...($userId === null ? [] : [$userId])]);
        $byPlace = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $ref = (string) $row['place_ref'];

            if (count($byPlace[$ref] ?? []) < $perPlace) {
                $byPlace[$ref][] = self::hydrate($row);
            }
        }

        return $byPlace;
    }

    /**
     * How many sayable facts each place has, whoever has heard them.
     *
     * @param list<string> $placeRefs
     * @return array<string, int>
     */
    public static function counts(array $placeRefs): array
    {
        return array_map('count', self::sayable($placeRefs, null, 1000));
    }

    /**
     * The active facts about these places, for the writer not to repeat.
     *
     * @param list<string> $placeRefs
     * @return list<array{place_ref: string, fact: string}>
     */
    public static function activeFor(array $placeRefs): array
    {
        $placeRefs = array_values(array_unique(array_filter($placeRefs)));

        if ($placeRefs === []) {
            return [];
        }

        $statement = Database::connection()->prepare(
            'SELECT place_ref, fact FROM place_facts WHERE status = ? AND place_ref IN (' . self::marks($placeRefs) . ') ORDER BY id'
        );
        $statement->execute([self::ACTIVE, ...$placeRefs]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** The user heard the fact: never said to them again, and counted as used. */
    public static function markPlayed(int $id, int $userId): bool
    {
        $insert = Database::connection()->prepare('INSERT IGNORE INTO fact_plays (fact_id, user_id) VALUES (?, ?)');
        $insert->execute([$id, $userId]);

        if ($insert->rowCount() === 0) {
            return false;
        }

        Database::connection()->prepare('UPDATE place_facts SET times_used = times_used + 1 WHERE id = ?')->execute([$id]);

        return true;
    }

    /**
     * "That's wrong" from $userId: counted once per user. At FLAG_LIMIT flags the fact is
     * retired. Returns the fact as it is now and whether this flag was new.
     *
     * @return array{fact: ?array, counted: bool}
     */
    public static function flag(int $id, int $userId): array
    {
        $connection = Database::connection();
        $insert = $connection->prepare('INSERT IGNORE INTO fact_flags (fact_id, user_id) VALUES (?, ?)');
        $insert->execute([$id, $userId]);
        $counted = $insert->rowCount() > 0;

        if ($counted) {
            // MariaDB applies SET left to right, so flag_count is already the new count here.
            $connection->prepare(
                "UPDATE place_facts SET flag_count = flag_count + 1, status = IF(flag_count >= ?, 'retired', status) WHERE id = ?"
            )->execute([self::FLAG_LIMIT, $id]);
        }

        return ['fact' => self::find($id), 'counted' => $counted];
    }

    public static function retireExpired(): int
    {
        $statement = Database::connection()->prepare(
            "UPDATE place_facts SET status = 'retired' WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= UTC_DATE()"
        );
        $statement->execute();

        return $statement->rowCount();
    }

    /**
     * For /admin/facts: newest first, filtered by status ('flagged' is active with flags), and a
     * search on the place or the text.
     *
     * @return array{rows: list<array>, total: int}
     */
    public static function search(string $query, string $filter, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $params = [];

        if ($query !== '') {
            $where[] = '(place_name LIKE ? OR fact LIKE ? OR place_ref LIKE ?)';
            $like = '%' . addcslashes($query, '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }

        $where[] = match ($filter) {
            'flagged' => "status = 'active' AND flag_count > 0",
            'retired' => "status = 'retired'",
            'time_sensitive' => 'time_sensitive = 1',
            'active' => "status = 'active'",
            default => '1 = 1',
        };

        $sql = ' FROM place_facts WHERE ' . implode(' AND ', $where);
        $count = Database::connection()->prepare('SELECT COUNT(*)' . $sql);
        $count->execute($params);
        $statement = Database::connection()->prepare('SELECT *' . $sql . ' ORDER BY flag_count DESC, id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset));
        $statement->execute($params);

        return ['rows' => array_map([self::class, 'hydrate'], $statement->fetchAll(\PDO::FETCH_ASSOC)), 'total' => (int) $count->fetchColumn()];
    }

    /** @return array<string, int> status => count, and flagged (active with flags) */
    public static function statusCounts(): array
    {
        $rows = Database::connection()->query(
            "SELECT status, COUNT(*) AS n, SUM(status = 'active' AND flag_count > 0) AS flagged FROM place_facts GROUP BY status"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $counts = ['active' => 0, 'retired' => 0, 'flagged' => 0];

        foreach ($rows as $row) {
            $counts[$row['status']] = (int) $row['n'];
            $counts['flagged'] += (int) $row['flagged'];
        }

        return $counts;
    }

    public static function updateContent(int $id, string $fact, string $category, bool $timeSensitive, ?string $expiresAt): void
    {
        $row = self::find($id);

        Database::connection()->prepare(
            'UPDATE place_facts SET fact = ?, category = ?, time_sensitive = ?, expires_at = ?, fact_hash = ? WHERE id = ?'
        )->execute([$fact, $category, $timeSensitive ? 1 : 0, $expiresAt, self::hash((string) ($row['place_ref'] ?? ''), $fact . '|' . $id), $id]);
    }

    /** Retired, or active again (flags cleared, so it starts over). */
    public static function setStatus(int $id, string $status): bool
    {
        $statement = Database::connection()->prepare(
            $status === self::ACTIVE
                ? "UPDATE place_facts SET status = 'active', flag_count = 0 WHERE id = ?"
                : "UPDATE place_facts SET status = 'retired' WHERE id = ?"
        );
        $statement->execute([$id]);

        if ($status === self::ACTIVE) {
            Database::connection()->prepare('DELETE FROM fact_flags WHERE fact_id = ?')->execute([$id]);
        }

        return $statement->rowCount() > 0;
    }

    public static function hash(string $placeRef, string $fact): string
    {
        $normalize = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text, 'UTF-8')));

        return sha1($placeRef . '|' . $normalize($fact));
    }

    public static function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'place_ref' => (string) $row['place_ref'],
            'region_key' => (string) $row['region_key'],
            'place_name' => (string) $row['place_name'],
            'category' => (string) $row['category'],
            'fact' => (string) $row['fact'],
            'confidence' => (float) $row['confidence'],
            'time_sensitive' => (bool) $row['time_sensitive'],
            'expires_at' => $row['expires_at'],
            'flag_count' => (int) $row['flag_count'],
            'times_used' => (int) $row['times_used'],
            'status' => (string) $row['status'],
            'model' => (string) $row['model'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
