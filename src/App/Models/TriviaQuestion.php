<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * Road Battle's shared question bank (database/migrations/024_create_trivia_questions_table.sql).
 * Shared across users on purpose; nothing in it names a user. Which questions a user has
 * been asked is answered through game_rounds and games, which are the user's.
 */
class TriviaQuestion
{
    public const ACTIVE = 'active';
    public const FLAGGED = 'flagged';
    public const RETIRED = 'retired';

    public const ANCHOR_TYPES = ['place', 'town', 'landmark', 'route', 'general'];
    public const CATEGORIES = ['history', 'geography', 'science', 'food', 'sports', 'pop_culture', 'nature'];
    public const DIFFICULTIES = ['easy', 'medium', 'hard'];
    public const AGE_GROUPS = ['kid', 'teen', 'adult'];

    /** A question is reused only when the model was at least this sure of it. */
    public const MIN_CONFIDENCE = 0.8;

    /** Disputes that take a question out of use. */
    public const FLAG_LIMIT = 3;

    public const GENERAL_REGION = 'general';

    public static function find(int $id): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM trivia_questions WHERE id = ? LIMIT 1');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row ? self::hydrate($row) : null;
    }

    /**
     * Stores a validated question. Returns its id, or the id of the same question already
     * stored (same text and answer, for the same difficulty and age group: the same words
     * written for teens are another row when written for adults, so each level can find it).
     */
    public static function create(array $question): int
    {
        $hash = self::hash((string) $question['question'], $question['answer'] . '|' . $question['difficulty'] . '|' . $question['age_group']);
        $statement = Database::connection()->prepare(
            'INSERT INTO trivia_questions
                (region_key, anchor_type, anchor_ref, category, difficulty, age_group, question, answer, accepted_answers, fact, confidence, time_sensitive, expires_at, model, question_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $statement->execute([
            $question['region_key'],
            $question['anchor_type'],
            $question['anchor_ref'],
            $question['category'],
            $question['difficulty'],
            $question['age_group'],
            $question['question'],
            $question['answer'],
            json_encode(array_values($question['accepted_answers']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $question['fact'],
            round((float) $question['confidence'], 2),
            !empty($question['time_sensitive']) ? 1 : 0,
            $question['expires_at'] ?? null,
            $question['model'],
            $hash,
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    /** Reuse tiers for a location question, nearest first (see candidates()). */
    public const NEARBY = 'nearby';
    public const COUNTY = 'county';
    public const STATE = 'state';
    public const TIERS = [self::NEARBY, self::COUNTY, self::STATE];

    /**
     * Active questions sure enough to ask and not expired, matching $criteria, that the user
     * has never been asked in any game (and so not in this one), least used first.
     *
     * A location question matches by tier:
     *   nearby  about one of the landmarks or towns given, or a place question (the county or
     *           the state) in one of the regions
     *   county  anything anchored in the county's region_key: a landmark there that isn't one
     *           of the nearest, another town in it
     *   state   anything anchored in the state, any county
     *
     * @param array{difficulty: ?string, age_group: ?string, category: ?string, regions: list<string>, landmarks: list<string>, towns: list<string>, general: bool, tier?: string, county?: ?string, state?: ?string} $criteria
     *   general true: general questions only. A null difficulty, age group or category
     *   matches any. tier defaults to nearby; county and state are the region keys it uses.
     * @param bool $unseenOnly false: anything not asked in $gameId, for when nothing new is left
     */
    public static function candidates(array $criteria, int $userId, int $gameId, bool $unseenOnly = true, int $limit = 10): array
    {
        $where = ['q.status = ?', 'q.confidence >= ?', '(q.expires_at IS NULL OR q.expires_at > UTC_DATE())'];
        $values = [self::ACTIVE, self::MIN_CONFIDENCE];

        foreach (['difficulty', 'age_group'] as $field) {
            if (($criteria[$field] ?? null) !== null) {
                $where[] = "q.{$field} = ?";
                $values[] = $criteria[$field];
            }
        }

        if (($criteria['category'] ?? null) !== null) {
            $where[] = 'q.category = ?';
            $values[] = $criteria['category'];
        }

        $tier = $criteria['tier'] ?? self::NEARBY;

        if ($criteria['general']) {
            $where[] = "q.anchor_type = 'general'";
        } elseif ($tier === self::COUNTY) {
            if (($criteria['county'] ?? null) === null) {
                return [];
            }

            $where[] = "q.anchor_type <> 'general' AND q.region_key = ?";
            $values[] = $criteria['county'];
        } elseif ($tier === self::STATE) {
            if (($criteria['state'] ?? null) === null) {
                return [];
            }

            $where[] = "q.anchor_type <> 'general' AND (q.region_key = ? OR q.region_key LIKE ?)";
            array_push($values, $criteria['state'], addcslashes($criteria['state'], '%_') . ':%');
        } else {
            $match = [];
            $regions = array_values(array_unique(array_filter($criteria['regions'])));
            $landmarks = array_values(array_unique(array_filter($criteria['landmarks'])));
            $towns = array_values(array_unique(array_filter($criteria['towns'])));

            if ($regions !== []) {
                $match[] = "(q.anchor_type IN ('place', 'route', 'town') AND q.region_key IN (" . self::marks($regions) . '))';
                array_push($values, ...$regions);
            }

            if ($landmarks !== []) {
                $match[] = "(q.anchor_type = 'landmark' AND q.anchor_ref IN (" . self::marks($landmarks) . '))';
                array_push($values, ...$landmarks);
            }

            if ($towns !== []) {
                $match[] = "(q.anchor_type = 'town' AND q.anchor_ref IN (" . self::marks($towns) . '))';
                array_push($values, ...$towns);
            }

            if ($match === []) {
                return [];
            }

            $where[] = '(' . implode(' OR ', $match) . ')';
        }

        // Never twice in one game; with $unseenOnly, never twice for the same user.
        $seen = $unseenOnly
            ? 'SELECT r.trivia_question_id FROM game_rounds r JOIN games g ON g.id = r.game_id WHERE g.user_id = ?'
            : 'SELECT r.trivia_question_id FROM game_rounds r JOIN games g ON g.id = r.game_id WHERE g.user_id = ? AND g.id = ?';
        $values[] = $userId;

        if (!$unseenOnly) {
            $values[] = $gameId;
        }

        $statement = Database::connection()->prepare(
            'SELECT q.* FROM trivia_questions q
             WHERE ' . implode(' AND ', $where) . " AND q.id NOT IN ({$seen})
             ORDER BY q.times_used ASC, q.flag_count ASC, q.id ASC
             LIMIT " . max(1, $limit)
        );
        $statement->execute($values);

        return array_map(self::hydrate(...), $statement->fetchAll());
    }

    /**
     * Short versions of the questions already in these regions (active ones, most used first),
     * so a question writer can be told what not to repeat.
     *
     * @param list<string> $regions region keys
     * @return list<string>
     */
    public static function summaries(array $regions, int $limit = 30, int $words = 14): array
    {
        $regions = array_values(array_unique(array_filter($regions)));

        if ($regions === []) {
            return [];
        }

        $statement = Database::connection()->prepare(
            'SELECT question FROM trivia_questions
             WHERE status = ? AND region_key IN (' . self::marks($regions) . ')
             ORDER BY times_used DESC, id DESC LIMIT ' . max(1, $limit)
        );
        $statement->execute([self::ACTIVE, ...$regions]);

        return array_map(static function (string $question) use ($words): string {
            $parts = preg_split('/\s+/u', trim($question)) ?: [];

            return count($parts) > $words ? implode(' ', array_slice($parts, 0, $words)) . '…' : trim($question);
        }, $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Active, unexpired questions in one region at one level: what a new question is checked
     * against. (The same question written for another age group or difficulty is that level's
     * own copy, not a repeat: each level only picks its own.)
     */
    public static function activeInRegion(string $regionKey, string $difficulty, string $ageGroup): array
    {
        $statement = Database::connection()->prepare(
            'SELECT * FROM trivia_questions
             WHERE status = ? AND region_key = ? AND difficulty = ? AND age_group = ? AND (expires_at IS NULL OR expires_at > UTC_DATE())'
        );
        $statement->execute([self::ACTIVE, $regionKey, $difficulty, $ageGroup]);

        return array_map(self::hydrate(...), $statement->fetchAll());
    }

    /** Retires every active or flagged question whose expiry has come. Returns how many. */
    public static function retireExpired(): int
    {
        $statement = Database::connection()->prepare(
            "UPDATE trivia_questions SET status = 'retired'
             WHERE status IN ('active', 'flagged') AND expires_at IS NOT NULL AND expires_at <= UTC_DATE()"
        );
        $statement->execute();

        return $statement->rowCount();
    }

    /**
     * For the admin view: flagged, time-sensitive and retired questions, flagged first.
     *
     * @return list<array>
     */
    public static function forReview(): array
    {
        $rows = Database::connection()->query(
            "SELECT * FROM trivia_questions
             WHERE status IN ('flagged', 'retired') OR time_sensitive = 1
             ORDER BY FIELD(status, 'flagged', 'active', 'retired'), flag_count DESC, expires_at ASC, id DESC
             LIMIT 500"
        )->fetchAll();

        return array_map(self::hydrate(...), $rows);
    }

    /**
     * Sets a question's status (a reviewer's decision). Reactivating clears its disputes, so it
     * takes FLAG_LIMIT new ones to flag it again. False when there is no such question.
     */
    public static function setStatus(int $id, string $status): bool
    {
        if (!in_array($status, [self::ACTIVE, self::FLAGGED, self::RETIRED], true)) {
            throw new \InvalidArgumentException("No trivia status {$status}.");
        }

        $statement = Database::connection()->prepare(
            'UPDATE trivia_questions SET status = ?, flag_count = IF(? = \'active\', 0, flag_count) WHERE id = ?'
        );
        $statement->execute([$status, $status, $id]);

        return self::find($id) !== null;
    }

    /** A reviewer's correction of the answer, the other accepted answers and the fact. */
    public static function updateContent(int $id, string $answer, array $accepted, string $fact): void
    {
        Database::connection()->prepare(
            'UPDATE trivia_questions SET answer = ?, accepted_answers = ?, fact = ? WHERE id = ?'
        )->execute([$answer, json_encode(array_values($accepted), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $fact, $id]);
    }

    public static function markUsed(int $id): void
    {
        Database::connection()->prepare('UPDATE trivia_questions SET times_used = times_used + 1 WHERE id = ?')->execute([$id]);
    }

    /**
     * One more dispute. At FLAG_LIMIT the question is flagged and no longer asked. Returns the
     * question as it is now.
     */
    public static function addFlag(int $id): ?array
    {
        $statement = Database::connection()->prepare(
            "UPDATE trivia_questions
             SET flag_count = flag_count + 1,
                 status = IF(flag_count >= ? AND status = 'active', 'flagged', status)
             WHERE id = ?"
        );
        // MariaDB applies SET left to right, so flag_count is already the new count here.
        $statement->execute([self::FLAG_LIMIT, $id]);

        return self::find($id);
    }

    public static function hash(string $question, string $answer): string
    {
        $normalize = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text, 'UTF-8')));

        return sha1($normalize($question) . '|' . $normalize($answer));
    }

    public static function hydrate(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['accepted_answers'] = json_decode((string) $row['accepted_answers'], true) ?: [];
        $row['confidence'] = (float) $row['confidence'];
        $row['times_used'] = (int) $row['times_used'];
        $row['flag_count'] = (int) $row['flag_count'];
        $row['time_sensitive'] = (bool) ($row['time_sensitive'] ?? false);
        $row['expires_at'] = $row['expires_at'] ?? null;

        return $row;
    }

    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
