<?php

namespace Keel\App\Controllers;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\OvernightReport;
use Keel\App\Models\OvernightStop;
use Keel\App\Models\Place;
use Keel\App\Models\Vehicle;
use Keel\App\Models\VehicleType;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\NavigationService;
use Keel\App\Services\Overnight\OvernightSearch;
use Keel\App\Services\Routing\RoutingException;
use Keel\Core\Auth;
use Keel\Core\Controller;
use Keel\Core\Env;
use Keel\Core\RateLimiter;
use Keel\Core\Request;
use Keel\Core\Session;

/**
 * Overnight during a drive (docs/overnight.md): finding a place to stop for the night ahead on
 * the route, making one the drive's stop, arriving there, and saying whether it had RV hookups.
 *
 * The search, like Look Ahead, takes only progress_m (and the range): no position. Choosing a
 * stop or dropping it sends the position a reroute sends, for the same purpose (a route from
 * where the vehicle is), and nothing is kept of it. Arriving plans on from the stop itself.
 * Another user's drive is a 404 everywhere.
 */
class OvernightController extends Controller
{
    /**
     * GET /api/navigation/{id}/overnight?progress_m=12345[&range_h=2]
     *
     * Places to stop for the night in the next range_h hours of driving (1 to 4, default 2),
     * soonest first. Anything else in the query is refused, as Look Ahead refuses it.
     */
    public function search(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $extra = array_diff(array_keys($_GET), ['progress_m', 'range_h']);

        if ($extra !== []) {
            $this->json(['error' => 'Send only progress_m and range_h.', 'errors' => ['query' => 'Only progress_m and range_h are accepted.']], 422);
        }

        $progress = $_GET['progress_m'] ?? null;
        $range = $_GET['range_h'] ?? (string) OvernightSearch::DEFAULT_RANGE_H;
        $errors = [];

        if (!is_numeric($progress) || (float) $progress < 0 || (float) $progress > NavigationService::MAX_DISTANCE_DRIVEN_M) {
            $errors['progress_m'] = 'progress_m must be metres along the route.';
        }

        if (!is_string($range) || !ctype_digit($range) || !in_array((int) $range, OvernightSearch::RANGE_HOURS, true)) {
            $errors['range_h'] = 'range_h must be one of ' . implode(', ', OvernightSearch::RANGE_HOURS) . '.';
        }

        if ($errors !== []) {
            $this->json(['error' => 'Check the overnight search.', 'errors' => $errors], 422);
        }

        if (!RateLimiter::attempt('overnight|user:' . $userId, max(1, (int) Env::get('OVERNIGHT_RATE_LIMIT_PER_MINUTE', 20)), 1)) {
            $this->json(['error' => 'Too many searches. Please wait a minute.'], 429);
        }

        $session = $this->activeSessionOrFail($id, $userId);
        Session::release();

        $route = NavigationSession::route($session);
        $vehicle = Vehicle::findForUser((int) $session['vehicle_id'], $userId);
        $line = RouteLine::fromRoute($route ?? []);
        $result = (new OvernightSearch())->search($line, (float) $progress, (int) $range, VehicleType::isLarge((string) ($vehicle['type'] ?? 'car')));

        $this->json($result + ['progress_m' => round(min($line->total, (float) $progress), 1)]);
    }

    /**
     * POST /api/navigation/{id}/stop {"ref": "stop:12" | "osm:node:123", "lat", "lng", "heading", "speed"}
     *
     * Makes the place the drive's stop and answers with the route to it (the vehicle's
     * restrictions applied). The position is a reroute's, validated the same way.
     */
    public function choose(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $session = $this->activeSessionOrFail($id, $userId);
        [$lat, $lng, $heading, $speed] = $this->position($request);
        $ref = $request->input('ref');
        $stop = is_string($ref) ? self::resolve($ref) : null;

        if ($stop === null) {
            $this->json(['error' => 'That place to stop wasn\'t found.', 'reason' => 'not_found'], 404);
        }

        if (!RateLimiter::attempt('overnight-stop|user:' . $userId, 6, 1)) {
            $this->json(['error' => 'Too many changes of stop. Please wait a minute.'], 429);
        }

        Session::release();

        try {
            $result = (new NavigationService())->goToStop($userId, $session, $stop, $lat, $lng, $heading, $speed);
        } catch (RoutingException $exception) {
            $this->json(['error' => $exception->getMessage(), 'reason' => $exception->reason], $exception->httpStatus());
        }

        $this->json($result);
    }

    /**
     * POST /api/navigation/{id}/stop/arrived: the vehicle is at its stop. The drive's route now
     * runs on from the stop to the destination; the stop stays, marked arrived. Also says
     * whether the user has already answered the hookups question for it.
     */
    public function arrived(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $session = $this->activeSessionOrFail($id, $userId);

        if (!NavigationSession::headingToStop($session)) {
            $this->json(['error' => 'This drive isn\'t heading to a stop.', 'reason' => 'no_stop'], 409);
        }

        Session::release();

        try {
            $result = (new NavigationService())->arriveAtStop($userId, $session);
        } catch (RoutingException $exception) {
            // The stop is reached either way; the way on can be planned when the drive resumes.
            $this->json(['error' => $exception->getMessage(), 'reason' => $exception->reason], $exception->httpStatus());
        }

        $existing = self::existingStop($result['stop']['ref']);
        $this->json($result + ['answered' => $existing === null ? null : OvernightReport::forUser($existing['id'], $userId)]);
    }

    /** POST /api/navigation/{id}/stop/clear {"lat", "lng", "heading", "speed"}: no stop; on to the destination. */
    public function clear(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $session = $this->activeSessionOrFail($id, $userId);
        [$lat, $lng, $heading, $speed] = $this->position($request);

        if (NavigationSession::stop($session) === null) {
            $this->json(['error' => 'This drive has no stop.', 'reason' => 'no_stop'], 409);
        }

        Session::release();

        try {
            $this->json((new NavigationService())->clearStop($userId, $session, $lat, $lng, $heading, $speed));
        } catch (RoutingException $exception) {
            $this->json(['error' => $exception->getMessage(), 'reason' => $exception->reason], $exception->httpStatus());
        }
    }

    /**
     * POST /api/navigation/{id}/stop/report {"has_hookups": true|false}
     *
     * "Did this place have RV hookups?", for the stop this drive arrived at (asked only once
     * parked there). One answer per user per stop, replaced if given again. It changes the
     * stop only when three users agree (OvernightStop::applyReports); a single report never does.
     */
    public function report(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $session = $this->sessionOr404($id, $userId);
        $stop = NavigationSession::stop($session);
        $answer = $request->input('has_hookups');

        if (!is_bool($answer)) {
            $this->json(['error' => 'Answer yes or no.', 'errors' => ['has_hookups' => 'has_hookups must be true or false.']], 422);
        }

        if ($stop === null || !$stop['arrived']) {
            $this->json(['error' => 'Reports are taken once you have arrived at a stop.', 'reason' => 'not_arrived'], 409);
        }

        if (!RateLimiter::attempt('overnight-report|user:' . $userId, 10, 1)) {
            $this->json(['error' => 'Too many reports. Please wait a minute.'], 429);
        }

        $row = self::stopRow($stop['ref']);

        if ($row === null) {
            $this->json(['error' => 'That stop is no longer listed.', 'reason' => 'not_found'], 404);
        }

        OvernightReport::record($row['id'], $userId, $answer);
        $status = OvernightStop::applyReports($row['id']);

        $this->json(['ref' => $stop['ref'], 'has_hookups' => $answer, 'rv_hookups' => $status]);
    }

    /**
     * The place a ref names, as a stop for a drive: {ref, label, lat, lng}, or null. A stop
     * must be current; an OSM ref must be a campground in the places table.
     */
    public static function resolve(string $ref): ?array
    {
        if (preg_match('/^stop:(\d{1,10})$/', $ref, $m) === 1) {
            $stop = OvernightStop::find((int) $m[1]);

            return $stop === null || $stop['retired_at'] !== null ? null : ['ref' => $ref, 'label' => OvernightStop::displayName($stop), 'lat' => $stop['lat'], 'lng' => $stop['lng']];
        }

        if (preg_match('/^osm:(node|way|relation):(\d{1,19})$/', $ref, $m) === 1) {
            $place = Place::findByOsm($m[1], (int) $m[2]);

            return $place === null || $place['category'] !== Place::CAMPGROUND ? null : ['ref' => $ref, 'label' => (string) ($place['name'] ?? 'Campground'), 'lat' => $place['lat'], 'lng' => $place['lng']];
        }

        return null;
    }

    /** The overnight_stops row for a ref, if there is one yet. */
    private static function existingStop(string $ref): ?array
    {
        if (preg_match('/^stop:(\d+)$/', $ref, $m) === 1) {
            return OvernightStop::find((int) $m[1]);
        }

        if (preg_match('/^osm:((?:node|way|relation):\d+)$/', $ref, $m) === 1) {
            return OvernightStop::findByOsmRef($m[1]);
        }

        return null;
    }

    /** The overnight_stops row for a ref, made for a campground on its first report. */
    private static function stopRow(string $ref): ?array
    {
        $existing = self::existingStop($ref);

        if ($existing !== null || preg_match('/^osm:(node|way|relation):(\d+)$/', $ref, $m) !== 1) {
            return $existing;
        }

        $place = Place::findByOsm($m[1], (int) $m[2]);

        return $place === null ? null : OvernightStop::forPlace($place);
    }

    /** @return array{0: float, 1: float, 2: ?float, 3: ?float} as POST .../reroute takes them */
    private function position(Request $request): array
    {
        $lat = $request->input('lat');
        $lng = $request->input('lng');
        $heading = $request->input('heading');
        $speed = $request->input('speed');
        $errors = [];

        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            $errors['position'] = 'Give the position as {"lat": ..., "lng": ...}.';
        }

        if ($heading !== null && (!is_numeric($heading) || (float) $heading < 0 || (float) $heading > 360)) {
            $errors['heading'] = 'heading must be degrees from north, 0 to 360, or null.';
        }

        if ($speed !== null && (!is_numeric($speed) || (float) $speed < 0 || (float) $speed > 100)) {
            $errors['speed'] = 'speed must be metres per second, or null.';
        }

        if ($errors !== []) {
            $this->json(['error' => 'Check the request.', 'errors' => $errors], 422);
        }

        return [round((float) $lat, 6), round((float) $lng, 6), $heading === null ? null : (float) $heading, $speed === null ? null : (float) $speed];
    }

    private function sessionOr404(string $id, int $userId): array
    {
        $session = ctype_digit($id) ? NavigationSession::findForUser((int) $id, $userId) : null;

        if ($session === null) {
            $this->json(['error' => 'This drive wasn\'t found.', 'reason' => 'not_found'], 404);
        }

        return $session;
    }

    private function activeSessionOrFail(string $id, int $userId): array
    {
        $session = $this->sessionOr404($id, $userId);

        if ($session['status'] !== NavigationSession::ACTIVE) {
            $this->json(['error' => 'This drive has already ended.', 'reason' => 'ended'], 409);
        }

        return $session;
    }
}
