<?php

namespace Keel\App\Controllers;

use Keel\App\Models\Game;
use Keel\App\Models\NavigationSession;
use Keel\App\Models\SavedRoute;
use Keel\App\Models\User;
use Keel\App\Models\Vehicle;
use Keel\App\Models\VehicleIcon;
use Keel\App\Models\VehicleType;
use Keel\App\Services\LookAhead\LookAheadProviders;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\LookAhead\Simulation\LookAheadSimulation;
use Keel\App\Services\Maps\MapTiles;
use Keel\App\Services\NavigationService;
use Keel\App\Services\Routing\RouteRanker;
use Keel\App\Services\Routing\RoutingException;
use Keel\App\Services\SavedRouteService;
use Keel\App\Services\Trivia\GameService;
use Keel\App\Services\Units;
use Keel\Core\Auth;
use Keel\Core\Controller;
use Keel\Core\Env;
use Keel\Core\RateLimiter;
use Keel\Core\Request;
use Keel\Core\Session;

/**
 * Turn-by-turn drives: the driving view (/navigate/{id}) and the JSON it and the map screen
 * call. Another user's drive is a 404 everywhere.
 */
class NavigationController extends Controller
{
    /**
     * GET /navigate/{id}. A drive that is not found, or has ended, gets a page that says so
     * instead of a broken driving view.
     */
    public function show(Request $request, string $id): void
    {
        $userId = (int) Auth::id();
        $session = ctype_digit($id) ? NavigationSession::findForUser((int) $id, $userId) : null;
        $route = $session !== null ? NavigationSession::route($session) : null;

        if ($session === null || $route === null || $session['status'] !== NavigationSession::ACTIVE) {
            http_response_code($session === null ? 404 : 200);
            $this->view('navigate.unavailable', [
                'title' => 'Navigation · Waypoint',
                'reason' => $session === null ? 'not_found' : 'ended',
                'session' => $session,
            ]);
            return;
        }

        $user = User::find($userId);
        $vehicle = Vehicle::findForUser((int) $session['vehicle_id'], $userId);
        $preferences = NavigationSession::preferences($session);
        $type = (string) ($vehicle['type'] ?? 'car');
        // A drive started before speed limits, or while the engine couldn't say, gets them now.
        $route = (new NavigationService())->routeForView($userId, $session, $route, $type);

        $this->view('navigate.show', [
            'title' => 'Navigating · Waypoint',
            'session' => $session,
            'route' => $route,
            'vehicle' => [
                'name' => (string) ($vehicle['name'] ?? 'Your vehicle'),
                'type' => $type,
                'emoji' => VehicleType::emoji($type),
                'icon' => VehicleIcon::symbol($type),
                'icon_color' => VehicleIcon::color($vehicle['icon_color'] ?? null),
                'large' => VehicleType::isLarge($type),
                'height' => isset($vehicle['height_m']) ? Units::formatLength($vehicle['height_m'], Units::normalizeSystem($user['unit_system'] ?? null)) : null,
            ],
            'unitSystem' => Units::normalizeSystem($preferences['unit_system'] ?? ($user['unit_system'] ?? null)),
            'tilesUrl' => MapTiles::browserUrl(),
            'simulate' => self::simulationAllowed() && $request->input('simulate') === '1',
            'lookAheadSimulation' => LookAheadProviders::simulationEnabled(),
            'spokenAlerts' => (int) ($user['spoken_alerts'] ?? 1) === 1,
            'spokenCategories' => User::spokenCategories($user),
            // A stop on the way (an overnight stop), if one was chosen; the route runs to it.
            'stop' => NavigationSession::stop($session),
            'trafficRefreshMinutes' => self::trafficRefreshMinutes(),
            // Road Battle: the drive's game, if one is going (a reload picks it up again).
            'battle' => ($game = Game::openForNavigation((int) $session['id'], $userId)) === null ? null : (new GameService())->state($game, $userId),
            'battleSpeechNotice' => !BattleController::speechAcknowledged($userId),
            'battleListenSeconds' => BattleController::listenSeconds($userId),
            // Discovery: how often a fun fact may be spoken (off, occasional, regular).
            'funFacts' => User::funFacts($user),
            'battlePausedListenSeconds' => BattleController::pausedListenSeconds(),
            'battleTypedBox' => BattleController::devTypedBox(),
        ]);
    }

    /**
     * POST /api/navigation/start, session JSON with X-CSRF-Token. Either a route just chosen
     * on the map, described the same way as when saving it:
     *   {"origin": {"lat", "lng", "label"}, "destination": {"lat", "lng", "label"},
     *    "vehicle_id": 3, "label": "fastest", "polyline": "..."}
     * or a saved route: {"saved_route_id": 12}. A saved route whose start was the user's own
     * location (origin_source 'device') also needs where the device is now, and is planned
     * fresh from there: {"saved_route_id": 12, "position": {"lat": 40.7, "lng": -111.8}}
     * (422 with reason needs_position without it). The position is sent in the body only.
     *
     * 201 with the drive and its route. 409 when the route shown has changed since it was
     * planned; 404 for a vehicle or saved route that is not the user's; otherwise the same
     * errors as POST /api/routes.
     */
    public function start(Request $request): never
    {
        $userId = (int) Auth::id();
        $perMinute = max(1, (int) Env::get('ROUTING_RATE_LIMIT_PER_MINUTE', 20));

        if (!RateLimiter::attempt('routes|user:' . $userId, $perMinute, 1)) {
            $this->json(['error' => 'Too many route requests. Please wait a minute and try again.'], 429);
        }

        Session::release();

        $unitSystem = Units::normalizeSystem(User::find($userId)['unit_system'] ?? null);
        $savedRouteId = $request->input('saved_route_id');

        try {
            if ($savedRouteId !== null && $savedRouteId !== '') {
                if (filter_var($savedRouteId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    $this->json(['error' => 'Check the route to start.', 'errors' => ['saved_route_id' => 'saved_route_id must be a saved route id.']], 422);
                }

                $saved = SavedRoute::findForUser((int) $savedRouteId, $userId);

                if ($saved === null) {
                    $this->json(['error' => 'Saved route not found.'], 404);
                }

                // Saved from the user's location: planned fresh from where the device is now.
                // A route saved from a picked place starts as saved (any position is ignored).
                if (SavedRoute::startsFromDevice($saved)) {
                    $position = $this->position($request->input('position'));

                    if ($position === null) {
                        $this->json([
                            'error' => 'This route starts from your location. Allow location, then start again.',
                            'reason' => 'needs_position',
                            'errors' => ['position' => 'Give the device\'s position as {"lat": ..., "lng": ...}.'],
                        ], 422);
                    }

                    $this->json((new NavigationService())->startFromSavedHere($userId, $saved, $unitSystem, $position), 201);
                }

                $this->json((new NavigationService())->startFromSaved($userId, $saved, $unitSystem), 201);
            }

            $errors = [];
            $origin = $this->place($request->input('origin'), 'starting point', 'origin', $errors);
            $destination = $this->place($request->input('destination'), 'destination', 'destination', $errors);

            $vehicleId = $request->input('vehicle_id');
            if (filter_var($vehicleId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $errors['vehicle_id'] = 'vehicle_id must be a vehicle id.';
            }

            $label = $request->input('label');
            if (!is_string($label) || !isset(RouteRanker::LABELS[$label])) {
                $errors['label'] = 'label must be one of: ' . implode(', ', array_keys(RouteRanker::LABELS)) . '.';
            }

            $polyline = $request->input('polyline');
            if (!is_string($polyline) || $polyline === '' || strlen($polyline) > 1000000) {
                $errors['polyline'] = 'polyline must be the route\'s encoded polyline.';
            }

            if ($errors !== []) {
                $this->json(['error' => 'Check the route to start.', 'errors' => $errors], 422);
            }

            $vehicle = Vehicle::findForUser((int) $vehicleId, $userId);

            if ($vehicle === null) {
                $this->json(['error' => 'Vehicle not found.'], 404);
            }

            $result = (new NavigationService())->startFromPlan($userId, $origin, $destination, $vehicle, $unitSystem, $label, $polyline);
        } catch (RoutingException $exception) {
            $this->json(['error' => $exception->getMessage(), 'reason' => $exception->reason], $exception->httpStatus());
        }

        if ($result === NavigationService::CHANGED) {
            $this->json([
                'error' => 'This route has changed since it was planned. Plan it again, then start.',
                'reason' => NavigationService::CHANGED,
            ], 409);
        }

        $this->json($result, 201);
    }

    /**
     * POST /api/navigation/{id}/reroute {"lat": 40.7, "lng": -111.8, "heading": 92, "speed": 26.8}
     *
     * heading is degrees from north and speed metres per second; both may be null. 200 with
     * one new route; 429 with retry_after within 10 seconds of the last reroute; 409 when the
     * drive has ended; 404 when it is not the user's; 422/503 when no route can be found.
     */
    public function reroute(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $session = $this->activeSessionOrFail($id, $userId);

        Session::release();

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
            $this->json(['error' => 'Check the reroute request.', 'errors' => $errors], 422);
        }

        try {
            $result = (new NavigationService())->reroute(
                $userId,
                $session,
                round((float) $lat, 6),
                round((float) $lng, 6),
                $heading === null ? null : (float) $heading,
                $speed === null ? null : (float) $speed,
            );
        } catch (RoutingException $exception) {
            $this->json(['error' => $exception->getMessage(), 'reason' => $exception->reason], $exception->httpStatus());
        }

        if ($result === null) {
            $this->json([
                'error' => 'Rerouted a moment ago. Try again in a few seconds.',
                'reason' => 'too_soon',
                'retry_after' => max(1, NavigationSession::secondsUntilReroute((int) $session['id'], $userId, NavigationService::REROUTE_INTERVAL_S)),
            ], 429);
        }

        $this->json($result);
    }

    /**
     * POST /api/navigation/{id}/end {"status": "completed", "distance_driven_m": 53120}
     *
     * Ending a drive that has already ended answers 200 with it unchanged, so a retried
     * request is harmless. 404 when it is not the user's.
     */
    public function end(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $session = $this->sessionOr404($id, $userId);
        $status = $request->input('status');
        $distance = $request->input('distance_driven_m');
        $errors = [];

        if (!is_string($status) || !in_array($status, NavigationSession::END_STATUSES, true)) {
            $errors['status'] = 'status must be completed or abandoned.';
        }

        if ($distance !== null && filter_var($distance, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => NavigationService::MAX_DISTANCE_DRIVEN_M]]) === false) {
            $errors['distance_driven_m'] = 'distance_driven_m must be whole metres, or null.';
        }

        if ($errors !== []) {
            $this->json(['error' => 'Check the request to end the drive.', 'errors' => $errors], 422);
        }

        if ($session['status'] === NavigationSession::ACTIVE) {
            (new NavigationService())->end($userId, (int) $session['id'], $status, $distance === null ? null : (int) $distance);
            // A Road Battle game played on this drive ends with it (its transcripts are deleted).
            (new GameService())->finishForNavigation((int) $session['id'], $userId);
            $session = NavigationSession::findForUser((int) $session['id'], $userId);
        }

        $this->json(['session' => [
            'id' => (int) $session['id'],
            'status' => (string) $session['status'],
            'reroute_count' => (int) $session['reroute_count'],
            'distance_driven_m' => $session['distance_driven_m'] === null ? null : (int) $session['distance_driven_m'],
        ]]);
    }

    /**
     * GET /api/navigation/{id}/lookahead?progress_m=12345[&traffic=0]
     *
     * Look Ahead for the next 100 miles of the drive's current route, from progress_m metres
     * along it. progress_m is the only thing about the drive the browser sends: a request
     * carrying anything else (a position, say) is refused, so coordinates never reach the server
     * this way. traffic=0 leaves traffic out (the driving view asks for it less often than for
     * weather, TRAFFIC_DRIVE_REFRESH_MINUTES); the answer then says traffic.refreshed false.
     * 404 when the drive is not the user's; 409 when it has ended; 429 over the limit.
     */
    public function lookAhead(Request $request, string $id): never
    {
        $userId = (int) Auth::id();
        $extra = array_diff(array_keys($_GET), ['progress_m', 'traffic']);
        $traffic = $_GET['traffic'] ?? '1';

        if ($extra !== []) {
            $this->json(['error' => 'Send only progress_m (and traffic).', 'errors' => ['query' => 'Only progress_m and traffic are accepted.']], 422);
        }

        if (!in_array($traffic, ['0', '1'], true)) {
            $this->json(['error' => 'Check the Look Ahead request.', 'errors' => ['traffic' => 'traffic must be 0 or 1.']], 422);
        }

        if (!RateLimiter::attempt('lookahead|user:' . $userId, max(1, (int) Env::get('LOOKAHEAD_RATE_LIMIT_PER_MINUTE', 30)), 1)) {
            $this->json(['error' => 'Too many Look Ahead requests. Please wait a minute.'], 429);
        }

        $session = $this->activeSessionOrFail($id, $userId);
        Session::release();

        $progress = $request->input('progress_m');

        if (!is_numeric($progress) || (float) $progress < 0 || (float) $progress > NavigationService::MAX_DISTANCE_DRIVEN_M) {
            $this->json(['error' => 'Check the Look Ahead request.', 'errors' => ['progress_m' => 'progress_m must be metres along the route.']], 422);
        }

        $this->json(LookAheadService::forSession($session, $userId, (float) $progress, $traffic === '1'));
    }

    /** How often the driving view asks for traffic, in minutes (weather stays every 5 min / 10 mi). */
    public static function trafficRefreshMinutes(): int
    {
        return max(1, min(60, (int) Env::get('TRAFFIC_DRIVE_REFRESH_MINUTES', 10)));
    }

    /**
     * POST /api/navigation/{id}/lookahead/simulate {"kind": "incident", "progress_m": 12345}
     *
     * Development only (LOOKAHEAD_SIMULATION on, never in production; 404 otherwise): injects a
     * pretend incident 20 mi ahead, heavy rain 45 mi ahead, or a 70 mi fuel gap, placed on the
     * drive's route by the server. Answers with the drive's Look Ahead, injection included.
     */
    public function simulateLookAhead(Request $request, string $id): never
    {
        if (!LookAheadProviders::simulationEnabled()) {
            $this->json(['error' => 'Not found.'], 404);
        }

        $userId = (int) Auth::id();
        $session = $this->activeSessionOrFail($id, $userId);
        $kind = $request->input('kind');
        $progress = $request->input('progress_m');

        if (!is_string($kind) || !in_array($kind, LookAheadSimulation::KINDS, true) || !is_numeric($progress) || (float) $progress < 0) {
            $this->json(['error' => 'kind must be ' . implode(', ', LookAheadSimulation::KINDS) . ', with progress_m.'], 422);
        }

        $line = RouteLine::fromRoute(NavigationSession::route($session) ?? []);
        $injections = LookAheadSimulation::inject(NavigationSession::simulation($session), $kind, $line, (float) $progress);
        NavigationSession::saveSimulation((int) $session['id'], $userId, $injections);
        Session::release();

        $this->json(LookAheadService::forSession(NavigationSession::findForUser((int) $session['id'], $userId), $userId, (float) $progress), 201);
    }

    /** The simulator is a development tool: never offered when APP_ENV is production. */
    public static function simulationAllowed(): bool
    {
        return Env::get('APP_ENV') !== 'production';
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

    /**
     * The device's {"lat": ..., "lng": ...} from the request body, rounded like a reroute's
     * position, or null when it is missing or out of range.
     *
     * @return ?array{lat: float, lng: float}
     */
    private function position(mixed $value): ?array
    {
        $lat = is_array($value) ? ($value['lat'] ?? null) : null;
        $lng = is_array($value) ? ($value['lng'] ?? null) : null;

        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return null;
        }

        return ['lat' => round((float) $lat, 6), 'lng' => round((float) $lng, 6)];
    }

    /**
     * A {"lat": ..., "lng": ..., "label": ...} from the request body, rounded like POST
     * /api/routes rounds its points so the plan matches the cached one.
     *
     * @return ?array{lat: float, lng: float, label: string}
     */
    private function place(mixed $value, string $name, string $field, array &$errors): ?array
    {
        $lat = is_array($value) ? ($value['lat'] ?? null) : null;
        $lng = is_array($value) ? ($value['lng'] ?? null) : null;
        $label = is_array($value) ? SavedRouteService::cleanName($value['label'] ?? null) : null;

        if (!is_numeric($lat) || !is_numeric($lng) || (float) $lat < -90 || (float) $lat > 90 || (float) $lng < -180 || (float) $lng > 180) {
            $errors[$field] = "Give the {$name} as {\"lat\": ..., \"lng\": ..., \"label\": ...}.";
            return null;
        }

        if ($label === null || mb_strlen($label) > SavedRouteService::PLACE_LABEL_MAX) {
            $errors[$field] = "Give the {$name} a label of at most " . SavedRouteService::PLACE_LABEL_MAX . ' characters.';
            return null;
        }

        return ['lat' => round((float) $lat, 6), 'lng' => round((float) $lng, 6), 'label' => $label];
    }
}
