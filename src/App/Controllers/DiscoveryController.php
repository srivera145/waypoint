<?php

namespace Keel\App\Controllers;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\PlaceFact;
use Keel\App\Models\User;
use Keel\App\Services\Discovery\FactService;
use Keel\App\Services\Geocoding\GeocodingException;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\NavigationService;
use Keel\Core\Auth;
use Keel\Core\Controller;
use Keel\Core\Env;
use Keel\Core\RateLimiter;
use Keel\Core\Request;
use Keel\Core\Session;

/**
 * Discovery during a drive (docs/discovery.md): fun facts about the states, towns and landmarks
 * the route passes. Like Look Ahead, the browser sends only how far along its route it is
 * (progress_m); where that is, and which places are near, is worked out here from the route.
 * Another user's drive is a 404.
 */
class DiscoveryController extends Controller
{
    /**
     * GET /api/navigation/{id}/discovery?progress_m=12345
     *
     * The triggers from just behind the car to 100 miles ahead, each with the facts this user
     * hasn't heard. Anything else in the query is refused.
     */
    public function window(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $progress = $this->progressOnly($_GET);

        if (!RateLimiter::attempt('discovery|user:' . $userId, max(1, (int) Env::get('DISCOVERY_RATE_LIMIT_PER_MINUTE', 30)), 1)) {
            $this->json(['error' => 'Too many requests. Please wait a minute.'], 429);
        }

        [$session, $route, $line] = $this->drive($id, $userId);
        $frequency = User::funFacts(User::find($userId));
        Session::release();

        if ($frequency === 'off') {
            $this->json(['triggers' => [], 'frequency' => 'off', 'from_m' => $progress, 'to_m' => $progress]);
        }

        try {
            $window = (new FactService())->window($session, $route, $line, $userId, $progress);
        } catch (GeocodingException) {
            $this->json(['error' => 'Fun facts aren\'t available right now.', 'reason' => 'unavailable'], 503);
        }

        $this->json($window + ['frequency' => $frequency, 'progress_m' => round(min($line->total, $progress), 1)]);
    }

    /**
     * POST /api/navigation/{id}/discovery/prepare {"progress_m": 12345}
     *
     * One step of getting facts ready for the next 90 minutes of the drive. The driving view
     * calls it without waiting, and again while ready is false.
     */
    public function prepare(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $progress = $request->input('progress_m');

        if ((!is_int($progress) && !is_float($progress)) || $progress < 0 || $progress > NavigationService::MAX_DISTANCE_DRIVEN_M) {
            $this->json(['error' => 'progress_m must be metres along the route.', 'errors' => ['progress_m' => 'progress_m must be metres along the route.']], 422);
        }

        if (!RateLimiter::attempt('discovery-prepare|user:' . $userId, 10, 1)) {
            $this->json(['error' => 'Too many requests. Please wait a minute.'], 429);
        }

        [$session, $route, $line] = $this->drive($id, $userId);
        $frequency = User::funFacts(User::find($userId));
        // Writing facts can take a while: other requests mustn't wait on the session.
        Session::release();
        @set_time_limit(150);

        try {
            $result = (new FactService())->prepare($session, $route, $line, $userId, (float) $progress, $frequency);
        } catch (GeocodingException) {
            $this->json(['error' => 'Fun facts aren\'t available right now.', 'reason' => 'unavailable', 'ready' => false], 503);
        }

        $this->json($result);
    }

    /** POST /api/facts/{id}/played: the user heard it, so it isn't said to them again. */
    public function played(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $fact = $this->factOr404($id);

        if (!RateLimiter::attempt('facts-played|user:' . $userId, 60, 1)) {
            $this->json(['error' => 'Too many requests. Please wait a minute.'], 429);
        }

        PlaceFact::markPlayed($fact['id'], $userId);
        $this->json(['ok' => true]);
    }

    /**
     * POST /api/facts/{id}/flag: "that's wrong". Once per user; three users retire the fact.
     * The message is what the voice says back.
     */
    public function flag(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $fact = $this->factOr404($id);

        if (!RateLimiter::attempt('facts-flag|user:' . $userId, 10, 1)) {
            $this->json(['error' => 'Too many requests. Please wait a minute.'], 429);
        }

        $result = PlaceFact::flag($fact['id'], $userId);
        $retired = ($result['fact']['status'] ?? null) === PlaceFact::RETIRED;
        $message = match (true) {
            !$result['counted'] => 'You\'ve already flagged that fact. Thanks.',
            $retired => 'Thanks. That fact has been flagged enough times that it won\'t be said again.',
            default => 'Thanks, I\'ve flagged that fact for review.',
        };

        $this->json(['counted' => $result['counted'], 'retired' => $retired, 'flag_count' => (int) ($result['fact']['flag_count'] ?? 0), 'message' => $message]);
    }

    /** progress_m from the query, the only thing accepted; a 422 otherwise. */
    private function progressOnly(array $query): float
    {
        $extra = array_diff(array_keys($query), ['progress_m']);
        $progress = $query['progress_m'] ?? null;

        if ($extra !== []) {
            $this->json(['error' => 'Send only progress_m.', 'errors' => ['query' => 'Only progress_m is accepted.']], 422);
        }

        if (!is_numeric($progress) || (float) $progress < 0 || (float) $progress > NavigationService::MAX_DISTANCE_DRIVEN_M) {
            $this->json(['error' => 'progress_m must be metres along the route.', 'errors' => ['progress_m' => 'progress_m must be metres along the route.']], 422);
        }

        return (float) $progress;
    }

    /** @return array{0: array, 1: array, 2: RouteLine} the user's active drive, its route and line */
    private function drive(string $id, int $userId): array
    {
        $session = ctype_digit($id) ? NavigationSession::findForUser((int) $id, $userId) : null;

        if ($session === null) {
            $this->json(['error' => 'This drive wasn\'t found.', 'reason' => 'not_found'], 404);
        }

        if ($session['status'] !== NavigationSession::ACTIVE) {
            $this->json(['error' => 'This drive has already ended.', 'reason' => 'ended'], 409);
        }

        $route = NavigationSession::route($session);

        if ($route === null) {
            $this->json(['error' => 'This drive has no route.', 'reason' => 'no_route'], 409);
        }

        return [$session, $route, RouteLine::fromRoute($route)];
    }

    private function factOr404(string $id): array
    {
        $fact = ctype_digit($id) ? PlaceFact::find((int) $id) : null;

        if ($fact === null) {
            $this->json(['error' => 'That fact wasn\'t found.', 'reason' => 'not_found'], 404);
        }

        return $fact;
    }
}
