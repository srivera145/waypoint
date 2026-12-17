<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * A Road Battle game with its players and rounds. Every query names the user, directly or
 * through the game, so another user's game, player or round is never found or changed.
 */
class Game
{
    public const SETUP = 'setup';
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const FINISHED = 'finished';

    public const THEMES = ['history', 'sports', 'nature', 'food'];
    public const ROUND_LIMITS = [10, 20];

    public const CORRECT = 'correct';
    public const NO_ANSWER = 'no_answer';
    public const SKIPPED = 'skipped';
    public const INTERRUPTED = 'interrupted';
    public const OUTCOMES = [self::CORRECT, self::NO_ANSWER, self::SKIPPED, self::INTERRUPTED];

    /** Outcomes that use up a round: an answered (or unanswered) question. */
    public const PLAYED = [self::CORRECT, self::NO_ANSWER];

    public static function findForUser(int $id, int $userId): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM games WHERE id = ? AND user_id = ? LIMIT 1');
        $statement->execute([$id, $userId]);
        $row = $statement->fetch();

        return $row ? self::hydrate($row) : null;
    }

    /** The unfinished game played during a drive, if there is one. */
    public static function openForNavigation(int $navigationSessionId, int $userId): ?array
    {
        $statement = Database::connection()->prepare(
            "SELECT * FROM games WHERE navigation_session_id = ? AND user_id = ? AND status <> 'finished' ORDER BY id DESC LIMIT 1"
        );
        $statement->execute([$navigationSessionId, $userId]);
        $row = $statement->fetch();

        return $row ? self::hydrate($row) : null;
    }

    /** @return list<array> the user's games, newest first */
    public static function recentForUser(int $userId, int $limit = 10): array
    {
        $statement = Database::connection()->prepare('SELECT * FROM games WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit));
        $statement->execute([$userId]);

        return array_map(self::hydrate(...), $statement->fetchAll());
    }

    /**
     * @param list<array{name: string, aliases: list<string>, age_group: string}> $players
     * Returns the new game's id. The navigation session, when given, must be the user's.
     */
    public static function create(int $userId, array $attributes, array $players): ?int
    {
        $navigationId = $attributes['navigation_session_id'] ?? null;

        if ($navigationId !== null && NavigationSession::findForUser((int) $navigationId, $userId) === null) {
            return null;
        }

        $connection = Database::connection();
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare(
                'INSERT INTO games (user_id, navigation_session_id, status, round_limit, theme, place_label, context_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $userId,
                $navigationId,
                self::SETUP,
                $attributes['round_limit'] ?? null,
                $attributes['theme'] ?? null,
                $attributes['place_label'] ?? null,
                isset($attributes['context']) ? json_encode($attributes['context'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            ]);
            $gameId = (int) $connection->lastInsertId();

            $insert = $connection->prepare('INSERT INTO game_players (game_id, name, aliases, age_group, position) VALUES (?, ?, ?, ?, ?)');

            foreach (array_values($players) as $index => $player) {
                $insert->execute([$gameId, $player['name'], json_encode(array_values($player['aliases']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $player['age_group'], $index + 1]);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return $gameId;
    }

    /** Sets the status; started_at on first going active, ended_at on finishing. */
    public static function setStatus(int $id, int $userId, string $status): bool
    {
        $statement = Database::connection()->prepare(
            "UPDATE games SET status = ?,
                started_at = IF(? = 'active' AND started_at IS NULL, NOW(), started_at),
                ended_at = IF(? = 'finished', NOW(), ended_at)
             WHERE id = ? AND user_id = ? AND status <> 'finished'"
        );
        $statement->execute([$status, $status, $status, $id, $userId]);

        return $statement->rowCount() > 0;
    }

    /** @return list<int> unfinished games of the user's, except $exceptId */
    public static function unfinishedIds(int $userId, int $exceptId = 0): array
    {
        $statement = Database::connection()->prepare("SELECT id FROM games WHERE user_id = ? AND status <> 'finished' AND id <> ?");
        $statement->execute([$userId, $exceptId]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /* --- Players ------------------------------------------------------------------ */

    /** @return list<array> the game's players in the order they were entered */
    public static function players(int $gameId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT p.* FROM game_players p JOIN games g ON g.id = p.game_id
             WHERE p.game_id = ? AND g.user_id = ? ORDER BY p.position'
        );
        $statement->execute([$gameId, $userId]);

        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['aliases'] = json_decode((string) $row['aliases'], true) ?: [];
            $row['score'] = (int) $row['score'];
            $row['streak'] = (int) $row['streak'];
            $row['best_streak'] = (int) $row['best_streak'];
            $row['position'] = (int) $row['position'];

            return $row;
        }, $statement->fetchAll());
    }

    /** Adds $points to a player's score (negative takes them back), and sets their streak. */
    public static function updatePlayer(int $gameId, int $userId, int $playerId, int $points, int $streak): void
    {
        $statement = Database::connection()->prepare(
            'UPDATE game_players p JOIN games g ON g.id = p.game_id
             SET p.score = p.score + ?, p.streak = ?, p.best_streak = GREATEST(p.best_streak, ?)
             WHERE p.id = ? AND p.game_id = ? AND g.user_id = ?'
        );
        $statement->execute([$points, $streak, $streak, $playerId, $gameId, $userId]);
    }

    /* --- Rounds ------------------------------------------------------------------- */

    /**
     * A new round, or null when the game is not the user's or has finished (one ending while a
     * round was being prepared gets no new round).
     */
    public static function createRound(int $gameId, int $userId, array $attributes): ?int
    {
        $statement = Database::connection()->prepare(
            "INSERT INTO game_rounds (game_id, trivia_question_id, round_number, target_player_id, intro, asked_at)
             SELECT id, ?, ?, ?, ?, NOW() FROM games WHERE id = ? AND user_id = ? AND status <> 'finished'"
        );
        $statement->execute([
            (int) $attributes['trivia_question_id'],
            (int) $attributes['round_number'],
            $attributes['target_player_id'] ?? null,
            $attributes['intro'] ?? null,
            $gameId,
            $userId,
        ]);

        return $statement->rowCount() > 0 ? (int) Database::connection()->lastInsertId() : null;
    }

    public static function round(int $roundId, int $gameId, int $userId): ?array
    {
        $statement = Database::connection()->prepare(
            'SELECT r.* FROM game_rounds r JOIN games g ON g.id = r.game_id
             WHERE r.id = ? AND r.game_id = ? AND g.user_id = ? LIMIT 1'
        );
        $statement->execute([$roundId, $gameId, $userId]);
        $row = $statement->fetch();

        return $row ? self::hydrateRound($row) : null;
    }

    /** @return list<array> the game's rounds, oldest first */
    public static function rounds(int $gameId, int $userId): array
    {
        $statement = Database::connection()->prepare(
            'SELECT r.* FROM game_rounds r JOIN games g ON g.id = r.game_id
             WHERE r.game_id = ? AND g.user_id = ? ORDER BY r.id'
        );
        $statement->execute([$gameId, $userId]);

        return array_map(self::hydrateRound(...), $statement->fetchAll());
    }

    /**
     * Resolves an open round. False when it was already resolved (a retried request) or is
     * not the user's.
     */
    public static function resolveRound(int $roundId, int $gameId, int $userId, string $outcome, ?int $winnerId = null, int $points = 0, ?string $transcript = null, ?int $timeoutPlayerId = null): bool
    {
        $statement = Database::connection()->prepare(
            'UPDATE game_rounds r JOIN games g ON g.id = r.game_id
             SET r.outcome = ?, r.resolved_at = NOW(), r.winner_player_id = ?, r.points = ?, r.transcript = ?, r.timeout_player_id = ?
             WHERE r.id = ? AND r.game_id = ? AND g.user_id = ? AND r.outcome IS NULL'
        );
        $statement->execute([$outcome, $winnerId, $points, $transcript, $timeoutPlayerId, $roundId, $gameId, $userId]);

        return $statement->rowCount() > 0;
    }

    /** Marks a round disputed, once. Its points become $points (0 after a reversal). */
    public static function markDisputed(int $roundId, int $gameId, int $userId, int $points, ?int $winnerId): bool
    {
        $statement = Database::connection()->prepare(
            'UPDATE game_rounds r JOIN games g ON g.id = r.game_id
             SET r.disputed_at = NOW(), r.points = ?, r.winner_player_id = ?
             WHERE r.id = ? AND r.game_id = ? AND g.user_id = ? AND r.disputed_at IS NULL'
        );
        $statement->execute([$points, $winnerId, $roundId, $gameId, $userId]);

        return $statement->rowCount() > 0;
    }

    /** True when the user has already disputed this question in another round. */
    public static function userDisputed(int $questionId, int $userId, int $exceptRoundId): bool
    {
        $statement = Database::connection()->prepare(
            'SELECT 1 FROM game_rounds r JOIN games g ON g.id = r.game_id
             WHERE r.trivia_question_id = ? AND g.user_id = ? AND r.disputed_at IS NOT NULL AND r.id <> ? LIMIT 1'
        );
        $statement->execute([$questionId, $userId, $exceptRoundId]);

        return (bool) $statement->fetchColumn();
    }

    /**
     * Ends the game: every open round is closed as skipped and every transcript deleted.
     * Scores, rounds and the questions asked stay, for the summary.
     */
    public static function finish(int $id, int $userId): void
    {
        $connection = Database::connection();
        $connection->prepare(
            "UPDATE game_rounds r JOIN games g ON g.id = r.game_id
             SET r.outcome = 'skipped', r.resolved_at = NOW()
             WHERE r.game_id = ? AND g.user_id = ? AND r.outcome IS NULL"
        )->execute([$id, $userId]);
        $connection->prepare(
            'UPDATE game_rounds r JOIN games g ON g.id = r.game_id
             SET r.transcript = NULL
             WHERE r.game_id = ? AND g.user_id = ?'
        )->execute([$id, $userId]);
        self::setStatus($id, $userId, self::FINISHED);
    }

    private static function hydrate(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['navigation_session_id'] = $row['navigation_session_id'] === null ? null : (int) $row['navigation_session_id'];
        $row['round_limit'] = $row['round_limit'] === null ? null : (int) $row['round_limit'];
        $row['context'] = json_decode((string) ($row['context_json'] ?? ''), true) ?: null;
        unset($row['context_json']);

        return $row;
    }

    private static function hydrateRound(array $row): array
    {
        foreach (['id', 'trivia_question_id', 'round_number', 'points'] as $key) {
            $row[$key] = (int) $row[$key];
        }

        foreach (['target_player_id', 'winner_player_id', 'timeout_player_id'] as $key) {
            $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        }

        return $row;
    }
}
