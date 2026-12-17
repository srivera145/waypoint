<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/** Questions generated per user per day (UTC): the daily generation cap. */
class TriviaUsage
{
    /**
     * Claims $count questions of today's allowance, atomically: false (and nothing claimed)
     * when that would take the user past $limit.
     */
    public static function claim(int $userId, int $count, int $limit): bool
    {
        $connection = Database::connection();
        $connection->prepare('INSERT IGNORE INTO trivia_generation_usage (user_id, day, questions) VALUES (?, UTC_DATE(), 0)')->execute([$userId]);

        $statement = $connection->prepare(
            'UPDATE trivia_generation_usage SET questions = questions + ?
             WHERE user_id = ? AND day = UTC_DATE() AND questions + ? <= ?'
        );
        $statement->execute([$count, $userId, $count, $limit]);

        return $statement->rowCount() > 0;
    }

    /**
     * Gives back $count questions claimed today: a batch thrown away unused (the game ended
     * while it was being written) doesn't count against the user.
     */
    public static function release(int $userId, int $count): void
    {
        Database::connection()->prepare(
            'UPDATE trivia_generation_usage SET questions = GREATEST(0, CAST(questions AS SIGNED) - ?) WHERE user_id = ? AND day = UTC_DATE()'
        )->execute([$count, $userId]);
    }

    /** claim() for Discovery's facts (their own column and limit). */
    public static function claimFacts(int $userId, int $count, int $limit): bool
    {
        $connection = Database::connection();
        $connection->prepare('INSERT IGNORE INTO trivia_generation_usage (user_id, day, questions) VALUES (?, UTC_DATE(), 0)')->execute([$userId]);

        $statement = $connection->prepare(
            'UPDATE trivia_generation_usage SET facts = facts + ?
             WHERE user_id = ? AND day = UTC_DATE() AND facts + ? <= ?'
        );
        $statement->execute([$count, $userId, $count, $limit]);

        return $statement->rowCount() > 0;
    }

    public static function releaseFacts(int $userId, int $count): void
    {
        Database::connection()->prepare(
            'UPDATE trivia_generation_usage SET facts = GREATEST(0, CAST(facts AS SIGNED) - ?) WHERE user_id = ? AND day = UTC_DATE()'
        )->execute([$count, $userId]);
    }

    public static function today(int $userId): int
    {
        $statement = Database::connection()->prepare('SELECT questions FROM trivia_generation_usage WHERE user_id = ? AND day = UTC_DATE()');
        $statement->execute([$userId]);

        return (int) ($statement->fetchColumn() ?: 0);
    }
}
