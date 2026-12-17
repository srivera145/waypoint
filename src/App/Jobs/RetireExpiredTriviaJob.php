<?php

namespace Keel\App\Jobs;

use Keel\App\Models\PlaceFact;
use Keel\App\Models\TriviaQuestion;
use Keel\Core\Database;
use Keel\Core\Queue;

/**
 * Once a day: every Road Battle question and Discovery fact whose expires_at has come is set to
 * retired. (They are never picked once expired anyway; this keeps the status honest for the
 * admin views.)
 *
 * Keel's queue has no scheduler, so the job queues its own next run, for 03:00 UTC the next day.
 * schedule() starts the chain (scripts/schedule_trivia_jobs.php) and never queues a second copy.
 * A worker must be running: php database/queue-work.php (or --once from cron).
 */
class RetireExpiredTriviaJob implements Job
{
    public const RUN_AT_UTC = '03:00';

    public function handle(array $data): void
    {
        $retired = TriviaQuestion::retireExpired();
        error_log("[Waypoint] Road Battle: retired {$retired} expired question(s).");
        $facts = PlaceFact::retireExpired();
        error_log("[Waypoint] Discovery: retired {$facts} expired fact(s).");

        self::schedule(excludeReserved: true);
    }

    /**
     * Queues the next run unless one is already waiting. $excludeReserved: called from the
     * running job, whose own row is still in the table until it finishes.
     *
     * @return bool whether a run was queued
     */
    public static function schedule(bool $excludeReserved = false, ?\DateTimeImmutable $now = null): bool
    {
        $statement = Database::connection()->prepare(
            'SELECT COUNT(*) FROM jobs WHERE job_class = ?' . ($excludeReserved ? ' AND reserved_at IS NULL' : '')
        );
        $statement->execute([self::class]);

        if ((int) $statement->fetchColumn() > 0) {
            return false;
        }

        Queue::push(self::class, [], 'default', self::secondsUntilNextRun($now));

        return true;
    }

    /** Seconds from $now to the next RUN_AT_UTC, at least a minute. */
    public static function secondsUntilNextRun(?\DateTimeImmutable $now = null): int
    {
        $utc = new \DateTimeZone('UTC');
        $now = ($now ?? new \DateTimeImmutable('now', $utc))->setTimezone($utc);
        $next = new \DateTimeImmutable($now->format('Y-m-d') . ' ' . self::RUN_AT_UTC . ':00', $utc);

        if ($next <= $now) {
            $next = $next->modify('+1 day');
        }

        return max(60, $next->getTimestamp() - $now->getTimestamp());
    }
}
