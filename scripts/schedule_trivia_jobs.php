<?php

declare(strict_types=1);

/**
 * Starts Road Battle's daily job (RetireExpiredTriviaJob) on Keel's queue, if it isn't queued
 * already. Safe to run on every deploy. A queue worker must be running for it to run:
 *
 *   php scripts/schedule_trivia_jobs.php
 *   php database/queue-work.php          (or: php database/queue-work.php --once, from cron)
 */

use Keel\App\Jobs\RetireExpiredTriviaJob;
use Keel\Core\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

Env::load(dirname(__DIR__));

$queued = RetireExpiredTriviaJob::schedule();
fwrite(STDOUT, $queued
    ? sprintf("Queued RetireExpiredTriviaJob to run in %d seconds (%s UTC).\n", RetireExpiredTriviaJob::secondsUntilNextRun(), RetireExpiredTriviaJob::RUN_AT_UTC)
    : "RetireExpiredTriviaJob is already queued.\n");
