<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * How often speech recognition works (speech_outcomes): counts per day, context, outcome,
 * platform and microphone. Never words, audio or who.
 */
class SpeechOutcome
{
    public const CONTEXTS = ['game', 'ask'];
    public const OUTCOMES = ['heard', 'low_confidence', 'not_heard'];
    public const PLATFORMS = ['app', 'browser'];
    public const MICROPHONES = ['bluetooth', 'phone', 'unknown'];

    /** Adds $count to today's (UTC) row for this combination. */
    public static function add(string $context, string $outcome, string $platform, string $microphone, int $count): void
    {
        Database::connection()->prepare(
            'INSERT INTO speech_outcomes (day, context, outcome, platform, microphone, count) VALUES (UTC_DATE(), ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE count = count + VALUES(count)'
        )->execute([$context, $outcome, $platform, $microphone, $count]);
    }

    /** @return list<array{day: string, context: string, outcome: string, platform: string, microphone: string, count: int}> */
    public static function since(string $day): array
    {
        $statement = Database::connection()->prepare('SELECT * FROM speech_outcomes WHERE day >= ? ORDER BY day, context, outcome, platform, microphone');
        $statement->execute([$day]);

        return array_map(static fn (array $row): array => ['count' => (int) $row['count']] + $row, $statement->fetchAll(\PDO::FETCH_ASSOC));
    }
}
