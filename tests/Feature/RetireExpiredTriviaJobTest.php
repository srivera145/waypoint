<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Jobs\RetireExpiredTriviaJob;
use Keel\App\Models\TriviaQuestion;
use Keel\Core\Database;
use Tests\TestCase;

/** The daily job: expired questions retired, and exactly one next run queued. */
class RetireExpiredTriviaJobTest extends TestCase
{
    private static function question(?string $expiresAt, string $status = 'active'): int
    {
        $id = TriviaQuestion::create([
            'region_key' => 'general',
            'anchor_type' => 'general',
            'anchor_ref' => null,
            'category' => 'sports',
            'difficulty' => 'medium',
            'age_group' => 'adult',
            'question' => 'Who is the champion ' . bin2hex(random_bytes(3)) . '?',
            'answer' => 'Somebody',
            'accepted_answers' => [],
            'fact' => 'A fact.',
            'confidence' => 0.9,
            'time_sensitive' => $expiresAt !== null,
            'expires_at' => $expiresAt,
            'model' => 'test',
        ]);
        Database::connection()->prepare('UPDATE trivia_questions SET status = ? WHERE id = ?')->execute([$status, $id]);

        return $id;
    }

    private static function jobs(): array
    {
        return Database::connection()->query("SELECT * FROM jobs WHERE job_class = 'Keel\\\\App\\\\Jobs\\\\RetireExpiredTriviaJob'")->fetchAll();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Database::connection()->exec('DELETE FROM jobs');
    }

    public function testExpiredQuestionsAreRetiredAndNothingElse(): void
    {
        $yesterday = gmdate('Y-m-d', strtotime('-1 day'));
        $expired = self::question($yesterday);
        $expiresToday = self::question(gmdate('Y-m-d'));
        $flaggedExpired = self::question($yesterday, 'flagged');
        $future = self::question(gmdate('Y-m-d', strtotime('+30 days')));
        $timeless = self::question(null);

        (new RetireExpiredTriviaJob())->handle([]);

        self::assertSame('retired', TriviaQuestion::find($expired)['status']);
        self::assertSame('retired', TriviaQuestion::find($expiresToday)['status'], 'expires_at is the first day it is no longer true.');
        self::assertSame('retired', TriviaQuestion::find($flaggedExpired)['status']);
        self::assertSame('active', TriviaQuestion::find($future)['status']);
        self::assertSame('active', TriviaQuestion::find($timeless)['status']);
    }

    public function testTheJobQueuesItsNextRunOnce(): void
    {
        self::assertTrue(RetireExpiredTriviaJob::schedule());
        self::assertFalse(RetireExpiredTriviaJob::schedule(), 'Already queued.');
        self::assertCount(1, self::jobs());

        // Running: its own row is reserved until it finishes, and it queues tomorrow's.
        Database::connection()->exec('UPDATE jobs SET reserved_at = NOW()');
        (new RetireExpiredTriviaJob())->handle([]);
        self::assertCount(2, self::jobs());
        (new RetireExpiredTriviaJob())->handle([]);
        self::assertCount(2, self::jobs(), 'Never a second waiting copy.');
    }

    public function testTheNextRunIsAt0300Utc(): void
    {
        $utc = new \DateTimeZone('UTC');

        self::assertSame(3600, RetireExpiredTriviaJob::secondsUntilNextRun(new \DateTimeImmutable('2026-11-20 02:00:00', $utc)));
        self::assertSame(23 * 3600, RetireExpiredTriviaJob::secondsUntilNextRun(new \DateTimeImmutable('2026-11-20 04:00:00', $utc)));
        self::assertSame(24 * 3600, RetireExpiredTriviaJob::secondsUntilNextRun(new \DateTimeImmutable('2026-11-20 03:00:00', $utc)));
    }
}
