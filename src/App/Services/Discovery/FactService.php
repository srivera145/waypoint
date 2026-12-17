<?php

namespace Keel\App\Services\Discovery;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\PlaceFact;
use Keel\App\Models\TriviaUsage;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Trivia\TriviaProvider;
use Keel\App\Services\Trivia\TriviaProviders;
use Keel\Core\Env;
use Keel\Core\RateLimiter;

/**
 * Discovery's facts for a drive.
 *
 *   plan()     the route's triggers (DiscoveryPlanner), worked out once per route and kept with
 *              the drive (navigation_sessions.discovery_json)
 *   prepare()  makes sure the places the drive will reach in the next PREPARE_AHEAD_S have facts:
 *              stored ones are reused (facts are shared by every user); for the rest, one batch
 *              is written per call (BATCH_PLACES places, PER_PLACE facts each), through the same
 *              writer as Road Battle's questions. The driving view calls it at the start and
 *              again as the drive goes on, in the background, so facts are ready before they
 *              are wanted and a short loss of signal costs nothing
 *   window()   the triggers from just behind the car to WINDOW_AHEAD_M ahead, each with the facts
 *              this user hasn't heard: what the driving view keeps and speaks from
 *
 * Writing is capped per user per day at FACTS_DAILY_LIMIT facts (default 150) and to
 * FACTS_GENERATION_PER_MINUTE batches a minute (default 2). A place whose batch failed isn't
 * asked about again for RETRY_AFTER_S.
 */
class FactService
{
    public const PER_PLACE = 3;
    public const BATCH_PLACES = 6;

    /** Facts are made ready this far ahead, in driving time (90 minutes). */
    public const PREPARE_AHEAD_S = 5400;

    /** A place with at least this many sayable facts needs no more. */
    public const ENOUGH = 2;

    public const WINDOW_AHEAD_M = 100 * RouteLine::METRES_PER_MILE;
    public const WINDOW_BEHIND_M = 3 * RouteLine::METRES_PER_MILE;

    public const RETRY_AFTER_S = 600;

    public const DEFAULT_DAILY_LIMIT = 150;

    /** The gap between spoken facts at each setting, in seconds (the driving view enforces it). */
    public const INTERVALS = ['occasional' => 1200, 'regular' => 600];

    private TriviaProvider $provider;
    private DiscoveryPlanner $planner;

    public function __construct(?TriviaProvider $provider = null, ?DiscoveryPlanner $planner = null)
    {
        $this->provider = $provider ?? TriviaProviders::resolve();
        $this->planner = $planner ?? new DiscoveryPlanner();
    }

    /** The drive's plan for its current route: stored, or worked out now and stored. */
    public function plan(array $session, array $route, RouteLine $line): array
    {
        $key = DiscoveryPlanner::routeKey($route);
        $stored = NavigationSession::perRoute($session, 'discovery_json', $key);

        if ($stored !== null) {
            return $stored;
        }

        $plan = $this->planner->plan($line) + ['route_key' => $key, 'attempted' => (object) []];
        NavigationSession::savePerRoute((int) $session['id'], (int) $session['user_id'], 'discovery_json', $plan);

        return $plan;
    }

    /**
     * One step of getting facts ready from $progressM on. ready: nothing left to write in range
     * (or nothing can be: off, capped).
     *
     * @return array{ready: bool, generated: int, places: list<string>, dropped: list<string>, reason: ?string}
     */
    public function prepare(array $session, array $route, RouteLine $line, int $userId, float $progressM, string $frequency): array
    {
        $result = ['ready' => true, 'generated' => 0, 'places' => [], 'dropped' => [], 'reason' => null];

        if ($frequency === 'off') {
            return ['reason' => 'off'] + $result;
        }

        $plan = $this->plan($session, $route, $line);
        $targets = self::targets($plan, $line, $progressM, self::INTERVALS[$frequency] ?? self::INTERVALS['occasional']);
        $counts = PlaceFact::counts(array_column($targets, 'place_ref'));
        $attempted = (array) ($plan['attempted'] ?? []);
        $now = time();
        // attempted: place_ref => [when, how many times]. A place is asked about again at once
        // the first time it comes back without facts, then only after RETRY_AFTER_S.
        $tries = static fn (string $ref): array => is_array($attempted[$ref] ?? null) ? [(int) $attempted[$ref][0], (int) $attempted[$ref][1]] : [(int) ($attempted[$ref] ?? 0), isset($attempted[$ref]) ? 1 : 0];
        $needed = array_values(array_filter($targets, static function (array $t) use ($counts, $tries, $now): bool {
            [$when, $times] = $tries($t['place_ref']);

            return ($counts[$t['place_ref']] ?? 0) < self::ENOUGH && ($times < 2 || $now - $when >= self::RETRY_AFTER_S);
        }));

        if ($needed === []) {
            return $result;
        }

        $batch = array_slice($needed, 0, self::BATCH_PLACES);
        $result['ready'] = count($needed) <= count($batch);
        $result['places'] = array_column($batch, 'name');

        if (!RateLimiter::attempt('facts-generate|user:' . $userId, max(1, (int) Env::get('FACTS_GENERATION_PER_MINUTE', 2)), 1)) {
            return ['ready' => false, 'reason' => 'throttled'] + $result;
        }

        $claimed = count($batch) * self::PER_PLACE;

        if (!TriviaUsage::claimFacts($userId, $claimed, self::dailyLimit())) {
            return ['ready' => true, 'reason' => 'capped'] + $result;
        }

        // Whatever happens, these places aren't asked about endlessly (see $tries above).
        foreach ($batch as $target) {
            [, $times] = $tries($target['place_ref']);
            $attempted[$target['place_ref']] = [$now, $now - $tries($target['place_ref'])[0] >= self::RETRY_AFTER_S ? 1 : $times + 1];
        }

        NavigationSession::savePerRoute((int) $session['id'], $userId, 'discovery_json', ['attempted' => (object) $attempted] + $plan);

        $written = $this->write($batch);
        $result['generated'] = $written['generated'];
        $result['dropped'] = $written['dropped'];

        if ($written['error'] !== null) {
            TriviaUsage::releaseFacts($userId, $claimed);
            return ['ready' => false, 'reason' => $written['error']] + $result;
        }

        // Only what was stored counts against the day.
        TriviaUsage::releaseFacts($userId, max(0, $claimed - $written['generated']));

        // A place the writer left out (it does, now and then) is asked about once more, next step.
        $after = PlaceFact::counts(array_column($batch, 'place_ref'));

        foreach ($batch as $target) {
            if (($after[$target['place_ref']] ?? 0) < self::ENOUGH && $attempted[$target['place_ref']][1] < 2) {
                $result['ready'] = false;
                $result['short'][] = $target['name'];
            }
        }

        return $result;
    }

    /**
     * Writes and stores facts for these triggers' places: one call to the writer.
     *
     * @param list<array> $triggers
     * @return array{generated: int, dropped: list<string>, error: ?string}
     */
    public function write(array $triggers): array
    {
        $places = [];

        foreach ($triggers as $trigger) {
            $places[] = [
                'ref' => $trigger['place_ref'],
                'kind' => $trigger['kind'],
                'name' => $trigger['name'],
                'county' => $trigger['county'] ?? null,
                'state' => $trigger['state'] ?? null,
                'landmark_kind' => $trigger['landmark_kind'] ?? null,
                'region_key' => $trigger['region_key'],
            ];
        }

        $stored = PlaceFact::activeFor(array_column($places, 'ref'));
        $brief = (new FactBrief($places, self::PER_PLACE))->withAvoid(array_slice($stored, -40));

        try {
            $raw = $this->provider->generateFacts($brief);
        } catch (\Throwable $exception) {
            error_log('[Waypoint] Discovery: fact writing failed: ' . $exception->getMessage());

            return ['generated' => 0, 'dropped' => [], 'error' => 'unavailable'];
        }

        $result = FactValidator::batch($raw, $brief, $stored);
        $model = $this->provider->model();

        foreach ($result['dropped'] as $reason) {
            error_log('[Waypoint] Discovery: dropped a fact: ' . $reason);
        }

        foreach ($result['facts'] as $fact) {
            PlaceFact::create($fact + ['model' => $model]);
        }

        return ['generated' => count($result['facts']), 'dropped' => $result['dropped'], 'error' => null];
    }

    /**
     * The triggers worth having facts for from $progressM to PREPARE_AHEAD_S ahead, nearest
     * first: those that could actually be said at this setting. Speaking is played out as the
     * driving view would: each trigger at the earliest moment in its window (along_m to until_m)
     * that is a whole interval after the last fact. One whose window is over by then is left
     * out, except a state line: its facts are written anyway (few, and shared by every driver).
     *
     * @return list<array>
     */
    public static function targets(array $plan, RouteLine $line, float $progressM, int $intervalS): array
    {
        $startS = $line->timeAt(max(0.0, min($line->total, $progressM)));
        $chosen = [];
        $free = $startS;

        foreach ((array) ($plan['triggers'] ?? []) as $trigger) {
            if ($trigger['until_m'] < $progressM || $trigger['place_ref'] === '') {
                continue;
            }

            $opens = max($startS, (float) $trigger['time_s']);

            if ($opens - $startS > self::PREPARE_AHEAD_S) {
                break;
            }

            $closes = $line->timeAt(min($line->total, (float) $trigger['until_m']));
            $speakAt = max($opens, $free);

            if ($speakAt <= $closes) {
                $chosen[] = $trigger;
                $free = $speakAt + $intervalS;
            } elseif ($trigger['kind'] === 'state') {
                $chosen[] = $trigger;
            }
        }

        return $chosen;
    }

    /**
     * The triggers near the car, each with the facts this user may hear (none they've heard),
     * for the driving view to keep and speak from.
     *
     * @return array{triggers: list<array>, from_m: float, to_m: float}
     */
    public function window(array $session, array $route, RouteLine $line, int $userId, float $progressM): array
    {
        $plan = $this->plan($session, $route, $line);
        $from = max(0.0, $progressM - self::WINDOW_BEHIND_M);
        $to = min($line->total, $progressM + self::WINDOW_AHEAD_M);
        $near = array_values(array_filter((array) $plan['triggers'], static fn (array $t): bool => $t['until_m'] >= $from && $t['along_m'] <= $to && $t['place_ref'] !== ''));
        $facts = PlaceFact::sayable(array_column($near, 'place_ref'), $userId, self::PER_PLACE);
        $triggers = [];

        foreach ($near as $trigger) {
            $triggers[] = [
                'key' => $trigger['key'],
                'kind' => $trigger['kind'],
                'name' => $trigger['name'],
                'place_ref' => $trigger['place_ref'],
                'along_m' => $trigger['along_m'],
                'until_m' => $trigger['until_m'],
                'facts' => array_map(static fn (array $fact): array => ['id' => $fact['id'], 'text' => $fact['fact'], 'category' => $fact['category']], $facts[$trigger['place_ref']] ?? []),
            ];
        }

        return ['triggers' => $triggers, 'from_m' => round($from, 1), 'to_m' => round($to, 1)];
    }

    public static function dailyLimit(): int
    {
        return max(0, (int) Env::get('FACTS_DAILY_LIMIT', self::DEFAULT_DAILY_LIMIT));
    }
}
