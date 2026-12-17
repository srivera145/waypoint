<?php

namespace Keel\App\Services;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\RoutePreference;
use Keel\App\Models\Vehicle;
use Keel\App\Services\Routing\Maneuver;
use Keel\App\Services\Routing\Polyline;
use Keel\App\Services\Routing\RoutePlanner;
use Keel\App\Services\Routing\RouteResult;
use Keel\App\Services\Routing\RoutingException;
use Keel\App\Services\Routing\RoutingProvider;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\Core\Activity;

/**
 * Starting, rerouting and ending turn-by-turn drives.
 *
 * A drive starts from a route Waypoint computed: one the user just picked on the map (planned
 * again here, a cache hit, and matched on label and polyline exactly like saving) or a saved
 * route. The browser never supplies the route itself.
 *
 * Positions reach the server only in a reroute, which plans from one and keeps nothing of it.
 */
class NavigationService
{
    /** One reroute per drive per this many seconds. */
    public const REROUTE_INTERVAL_S = 10;

    /** Below this speed (5 mph), a phone's heading is noise, so a reroute ignores it. */
    public const MIN_HEADING_SPEED_MPS = 2.2352;

    /** Same meaning as SavedRouteService::CHANGED: the route on screen is stale. */
    public const CHANGED = SavedRouteService::CHANGED;

    /** The start's label when a drive is planned from where the device is (the map's wording). */
    public const DEVICE_ORIGIN_LABEL = 'Your location';

    /** The longest distance a drive can report, in metres: a very long day. */
    public const MAX_DISTANCE_DRIVEN_M = 5000000;

    /** Made on first use, so ending a drive never depends on routing being set up. */
    public function __construct(private ?RoutePlanner $planner = null, private ?RoutingProvider $provider = null)
    {
    }

    /**
     * @param array{lat: float, lng: float, label: string} $origin
     * @param array{lat: float, lng: float, label: string} $destination
     * @param array $vehicle a vehicles row the user owns
     * @return array|string the start payload, or CHANGED when the route no longer matches
     * @throws RoutingException
     */
    public function startFromPlan(int $userId, array $origin, array $destination, array $vehicle, string $unitSystem, string $label, string $polyline): array|string
    {
        $this->planner ??= new RoutePlanner();
        $plan = $this->planner->plan($userId, $origin, $destination, $vehicle, $unitSystem);

        foreach ($plan['options'] as $option) {
            if ($option['label'] === $label && $option['polyline'] === $polyline) {
                return $this->open($userId, $vehicle, $destination, $unitSystem, self::routeFromOption($option, $plan['notices']));
            }
        }

        return self::CHANGED;
    }

    /**
     * A saved route, as saved when it carries turn-by-turn steps in the user's current units.
     * Otherwise (saved before navigation existed, or in other units) it is planned again from
     * the same two places and the option with the same label is driven, else the recommended one.
     *
     * @param array $savedRoute a saved_routes row the user owns
     * @throws RoutingException
     */
    public function startFromSaved(int $userId, array $savedRoute, string $unitSystem): array
    {
        $vehicle = Vehicle::findForUser((int) $savedRoute['vehicle_id'], $userId);
        $request = json_decode((string) $savedRoute['request_json'], true) ?: [];
        $summary = json_decode((string) $savedRoute['summary_json'], true) ?: [];
        $option = is_array($summary['option'] ?? null) ? $summary['option'] : [];
        $origin = $request['origin'] ?? null;
        $destination = $request['destination'] ?? null;

        if ($vehicle === null || !is_array($origin) || !is_array($destination)) {
            throw RoutingException::noRoute('This saved route is missing its vehicle or its places. Plan it again from the map.');
        }

        $usable = ($option['maneuvers'] ?? []) !== [] && ($summary['unit_system'] ?? null) === $unitSystem;

        if ($usable) {
            $route = self::routeFromOption($option, (array) ($summary['notices'] ?? []));
        } else {
            $this->planner ??= new RoutePlanner();
            $plan = $this->planner->plan($userId, $origin, $destination, $vehicle, $unitSystem);
            $chosen = null;

            foreach ($plan['options'] as $candidate) {
                if ($candidate['label'] === ($option['label'] ?? null)) {
                    $chosen = $candidate;
                    break;
                }
            }

            $chosen ??= $plan['options'][RoutePlanner::recommendedIndex($plan['options'], (string) $vehicle['type'])];
            $route = self::routeFromOption($chosen, $plan['notices']) + ['replanned' => true];
        }

        return $this->open($userId, $vehicle, $destination, $unitSystem, $route, (int) $savedRoute['id'], $savedRoute['trip_id'] === null ? null : (int) $savedRoute['trip_id']);
    }

    /**
     * A saved route that started from the user's own location (origin_source 'device'): where
     * they were when they saved it means nothing now, so it is planned fresh from where the
     * device is, to the saved destination, with the saved route's vehicle and preferences (the
     * personality it was saved with, which is all a saved route keeps of them, over the
     * vehicle's current preferences for the rest). The option with the saved label is driven,
     * else the recommended one, and the drive reroutes with the same preferences. The position
     * is used for this plan only: the drive keeps none of it beyond the route itself, as a start
     * from the map does.
     *
     * @param array $savedRoute a saved_routes row the user owns, starting from the device
     * @param array{lat: float, lng: float} $position where the device is now
     * @throws RoutingException
     */
    public function startFromSavedHere(int $userId, array $savedRoute, string $unitSystem, array $position): array
    {
        $vehicle = Vehicle::findForUser((int) $savedRoute['vehicle_id'], $userId);
        $request = json_decode((string) $savedRoute['request_json'], true) ?: [];
        $summary = json_decode((string) $savedRoute['summary_json'], true) ?: [];
        $savedLabel = is_array($summary['option'] ?? null) ? ($summary['option']['label'] ?? null) : null;
        $destination = $request['destination'] ?? null;

        if ($vehicle === null || !is_array($destination)) {
            throw RoutingException::noRoute('This saved route is missing its vehicle or its destination. Plan it again from the map.');
        }

        $origin = ['lat' => (float) $position['lat'], 'lng' => (float) $position['lng'], 'label' => self::DEVICE_ORIGIN_LABEL];
        $preferences = RoutePreference::effectiveForVehicle((int) $vehicle['id'], $userId);

        if (in_array($request['personality'] ?? null, RoutePreference::PERSONALITIES, true)) {
            $preferences['personality'] = $request['personality'];
        }

        $this->planner ??= new RoutePlanner();
        $plan = $this->planner->plan($userId, $origin, $destination, $vehicle, $unitSystem, $preferences);
        $chosen = null;

        foreach ($plan['options'] as $candidate) {
            if ($candidate['label'] === $savedLabel) {
                $chosen = $candidate;
                break;
            }
        }

        $chosen ??= $plan['options'][RoutePlanner::recommendedIndex($plan['options'], (string) $vehicle['type'])];
        $route = self::routeFromOption($chosen, $plan['notices']) + ['replanned' => true, 'from_here' => true];

        return $this->open($userId, $vehicle, $destination, $unitSystem, $route, (int) $savedRoute['id'], $savedRoute['trip_id'] === null ? null : (int) $savedRoute['trip_id'], $preferences);
    }

    /**
     * One new route to the drive's destination from where the vehicle is, with the vehicle and
     * preferences it started with. Returns null when the drive rerouted under
     * REROUTE_INTERVAL_S seconds ago.
     *
     * @param array $session an active navigation_sessions row the user owns
     * @return ?array{route: array, reroute_count: int}
     * @throws RoutingException
     */
    public function reroute(int $userId, array $session, float $lat, float $lng, ?float $heading, ?float $speedMps): ?array
    {
        $id = (int) $session['id'];

        if (!NavigationSession::claimReroute($id, $userId, self::REROUTE_INTERVAL_S)) {
            return null;
        }

        // To the stop on the way while there is one, else to the destination.
        $stop = NavigationSession::headingToStop($session) ? NavigationSession::stop($session) : null;
        $route = $this->routeFor($userId, $session, ['lat' => $lat, 'lng' => $lng], $heading, $speedMps, $stop ?? self::destination($session));

        // The drive's route is now this one: Look Ahead and a reload read it from here.
        NavigationSession::updateRoute($id, $userId, $route);

        return ['route' => $route, 'reroute_count' => NavigationSession::recordReroute($id, $userId)];
    }

    /**
     * A place to stop on the way (an overnight stop the driver chose): the route now runs from
     * where the vehicle is to the stop, with the drive's vehicle and preferences, so its size
     * and weight restrictions apply. The position is the one a reroute sends, used the same way
     * and kept nowhere. Replaces any stop chosen before.
     *
     * @param array{ref: string, label: string, lat: float, lng: float} $stop
     * @return array{route: array, stop: array}
     * @throws RoutingException
     */
    public function goToStop(int $userId, array $session, array $stop, float $lat, float $lng, ?float $heading, ?float $speedMps): array
    {
        $stop = ['ref' => $stop['ref'], 'label' => mb_substr($stop['label'], 0, SavedRouteService::PLACE_LABEL_MAX), 'lat' => round($stop['lat'], 6), 'lng' => round($stop['lng'], 6), 'arrived' => false];
        $route = $this->routeFor($userId, $session, ['lat' => $lat, 'lng' => $lng], $heading, $speedMps, $stop);

        NavigationSession::updateStopAndRoute((int) $session['id'], $userId, $stop, $route);
        Activity::log('navigation.stop_added', 'NavigationSession', (int) $session['id'], ['ref' => $stop['ref']]);

        return ['route' => $route, 'stop' => $stop];
    }

    /**
     * Arrived at the stop: the drive goes on to its destination from the stop itself (its own
     * coordinates, so the browser sends no position), ready for whenever the driver sets off.
     * The stop stays on the drive, marked arrived, so a report on its hookups can be given.
     *
     * @return array{route: array, stop: array}
     * @throws RoutingException
     */
    public function arriveAtStop(int $userId, array $session): array
    {
        $stop = NavigationSession::stop($session);

        if ($stop === null) {
            throw new \LogicException('This drive has no stop.');
        }

        $route = $this->routeFor($userId, $session, ['lat' => $stop['lat'], 'lng' => $stop['lng']], null, null, self::destination($session));
        $stop['arrived'] = true;
        NavigationSession::updateStopAndRoute((int) $session['id'], $userId, $stop, $route);

        return ['route' => $route, 'stop' => $stop];
    }

    /**
     * Drops the stop: the route runs from where the vehicle is to the destination again.
     *
     * @return array{route: array}
     * @throws RoutingException
     */
    public function clearStop(int $userId, array $session, float $lat, float $lng, ?float $heading, ?float $speedMps): array
    {
        $route = $this->routeFor($userId, $session, ['lat' => $lat, 'lng' => $lng], $heading, $speedMps, self::destination($session));
        NavigationSession::updateStopAndRoute((int) $session['id'], $userId, null, $route);

        return ['route' => $route];
    }

    /** @return array{lat: float, lng: float, label: string} */
    private static function destination(array $session): array
    {
        return ['lat' => (float) $session['destination_lat'], 'lng' => (float) $session['destination_lng'], 'label' => (string) $session['destination_label']];
    }

    /**
     * One route from $from to $to with the drive's vehicle and preferences, speed limits added.
     *
     * @throws RoutingException
     */
    private function routeFor(int $userId, array $session, array $from, ?float $heading, ?float $speedMps, array $to): array
    {
        $vehicle = Vehicle::findForUser((int) $session['vehicle_id'], $userId);

        if ($vehicle === null) {
            throw RoutingException::noRoute('This drive\'s vehicle no longer exists.');
        }

        $preferences = NavigationSession::preferences($session);
        $unitSystem = Units::normalizeSystem($preferences['unit_system'] ?? null);
        $moving = $heading !== null && $speedMps !== null && $speedMps >= self::MIN_HEADING_SPEED_MPS;
        $original = NavigationSession::route($session) ?? [];

        $this->planner ??= new RoutePlanner();
        $result = $this->planner->reroute(
            ['lat' => (float) $from['lat'], 'lng' => (float) $from['lng']],
            $moving ? $heading : null,
            ['lat' => (float) $to['lat'], 'lng' => (float) $to['lng']],
            $vehicle,
            $preferences + RoutePreference::DEFAULTS,
            $unitSystem,
        );

        return $this->withSpeedLimits(
            self::routeFromResult($result['route'], (string) ($original['label'] ?? 'reroute'), (string) ($original['title'] ?? 'New route'), $result['notices']),
            (string) $vehicle['type'],
        );
    }

    /** False when the drive is not the user's or has already ended. */
    public function end(int $userId, int $sessionId, string $status, ?int $distanceDrivenM): bool
    {
        if (!NavigationSession::end($sessionId, $userId, $status, $distanceDrivenM)) {
            return false;
        }

        Activity::log('navigation.ended', 'NavigationSession', $sessionId, ['status' => $status]);

        return true;
    }

    /**
     * The route with its posted speed limits added as speed_limits ([from, to, km/h] spans,
     * from and to being indexes of its points) when the engine can say. When it can't, the
     * route goes without them: a drive never waits on them, the driving view shows the speed
     * alone, and its next load tries again (routeForView).
     */
    public function withSpeedLimits(array $route, string $vehicleType): array
    {
        $polyline = $route['polyline'] ?? null;

        if (array_key_exists('speed_limits', $route) || !is_string($polyline) || $polyline === ''
            || (int) ($route['polyline_precision'] ?? Polyline::PRECISION) !== Polyline::PRECISION) {
            return $route;
        }

        try {
            $this->provider ??= RoutingProviders::resolve();
            $route['speed_limits'] = $this->provider->speedLimits($polyline, $vehicleType);
        } catch (RoutingException) {
            // Logged by the provider; the route is driven without limits.
        }

        return $route;
    }

    /**
     * A drive's route for the driving view, with speed limits added and kept when it has none
     * yet (started before Waypoint had them, or while the engine couldn't say). The stored
     * route is replaced only if it is still the one read, so a reroute meanwhile wins.
     *
     * @param array $session the active navigation_sessions row the route came from
     */
    public function routeForView(int $userId, array $session, array $route, string $vehicleType): array
    {
        if (array_key_exists('speed_limits', $route)) {
            return $route;
        }

        $route = $this->withSpeedLimits($route, $vehicleType);

        if (array_key_exists('speed_limits', $route)) {
            NavigationSession::updateRouteIfUnchanged((int) $session['id'], $userId, (string) $session['route_json'], $route);
        }

        return $route;
    }

    /** What the driving view needs about a drive and its route. */
    public static function payload(array $session, array $route): array
    {
        return [
            'session' => [
                'id' => (int) $session['id'],
                'status' => (string) $session['status'],
                'reroute_count' => (int) $session['reroute_count'],
            ],
            'url' => '/navigate/' . (int) $session['id'],
            'route' => $route,
        ];
    }

    /** A planned option (RoutePlanner::plan) as a route to drive. */
    public static function routeFromOption(array $option, array $notices): array
    {
        return [
            'label' => (string) $option['label'],
            'title' => (string) ($option['title'] ?? ''),
            'polyline' => (string) $option['polyline'],
            'polyline_precision' => (int) ($option['polyline_precision'] ?? Polyline::PRECISION),
            'distance_m' => (float) $option['summary']['distance_m'],
            'duration_s' => (float) $option['summary']['duration_s'],
            'maneuvers' => array_values((array) ($option['maneuvers'] ?? [])),
            'notices' => array_values(array_map('strval', $notices)),
        ];
    }

    private static function routeFromResult(RouteResult $result, string $label, string $title, array $notices): array
    {
        return [
            'label' => $label,
            'title' => $title,
            'polyline' => $result->polyline,
            'polyline_precision' => Polyline::PRECISION,
            'distance_m' => $result->distanceM,
            'duration_s' => $result->durationS,
            'maneuvers' => array_map(static fn (Maneuver $maneuver): array => $maneuver->toArray(), $result->maneuvers),
            'notices' => $notices,
        ];
    }

    /**
     * @param array{lat: float, lng: float, label: string} $destination
     * @param ?array $preferences what the route was planned with, for its reroutes; the
     *                            vehicle's effective preferences when null
     */
    private function open(int $userId, array $vehicle, array $destination, string $unitSystem, array $route, ?int $savedRouteId = null, ?int $tripId = null, ?array $preferences = null): array
    {
        $preferences = array_intersect_key(
            $preferences ?? RoutePreference::effectiveForVehicle((int) $vehicle['id'], $userId),
            RoutePreference::DEFAULTS,
        ) + ['unit_system' => $unitSystem];
        $route = $this->withSpeedLimits($route, (string) $vehicle['type']);

        $id = NavigationSession::create($userId, [
            'vehicle_id' => (int) $vehicle['id'],
            'trip_id' => $tripId,
            'saved_route_id' => $savedRouteId,
            'destination_label' => mb_substr((string) $destination['label'], 0, SavedRouteService::PLACE_LABEL_MAX),
            'destination_lat' => (float) $destination['lat'],
            'destination_lng' => (float) $destination['lng'],
            'preferences' => $preferences,
            'route' => $route,
        ]);

        if ($id === null) {
            throw new \RuntimeException('The vehicle, trip or saved route for a drive was not the user\'s.');
        }

        NavigationSession::abandonActiveForUser($userId, $id);
        Activity::log('navigation.started', 'NavigationSession', $id, ['label' => $route['label']]);

        return self::payload(NavigationSession::findForUser($id, $userId), $route);
    }
}
