<?php

namespace Keel\App\Services\Routing;

use Keel\App\Models\RouteCache;
use Keel\App\Models\RoutePreference;
use Keel\App\Models\VehicleType;
use Keel\App\Services\Units;
use Keel\Core\Env;

/**
 * Plans the route options for one request: provider routes, elevation for each, then ranking
 * and explanations.
 *
 * What is cached is the expensive part, the provider's routes and their elevation stats, keyed
 * on everything that changes them. Ranking and wording run every time, so a new max grade or
 * unit setting takes effect at once instead of after the cache expires.
 */
class RoutePlanner
{
    public const CLEARANCE_NOTICE = 'Clearance data comes from OpenStreetMap and may be incomplete. Watch posted clearances.';

    /**
     * Part of every cache key. Raise it when what is cached changes shape, so entries written
     * before the change (version 1 had no maneuvers) are never read back.
     */
    private const CACHE_VERSION = 2;

    private RoutingProvider $provider;

    /** @throws RoutingException when no provider is configured */
    public function __construct(?RoutingProvider $provider = null)
    {
        $this->provider = $provider ?? RoutingProviders::resolve();
    }

    /**
     * @param array{lat: float, lng: float} $origin
     * @param array{lat: float, lng: float} $destination
     * @param array $vehicle a vehicles row the user owns
     * @param ?array $preferences route_preferences fields to plan with; the vehicle's effective
     *                            preferences when null (every caller but a saved route's fresh start)
     * @return array the response body for POST /api/routes
     * @throws RoutingException when the engine is down or there is no route; never a stand-in route
     */
    public function plan(int $userId, array $origin, array $destination, array $vehicle, string $unitSystem, ?array $preferences = null): array
    {
        $preferences ??= RoutePreference::effectiveForVehicle((int) $vehicle['id'], $userId);
        $request = RouteRequest::forVehicle($origin, $destination, $vehicle, $preferences, $unitSystem);
        [$candidates, $cached] = $this->candidates($userId, $request);

        $options = (new RouteRanker())->rank($candidates, $preferences, $request->vehicleType);

        if ($options === []) {
            throw RoutingException::noRoute('Every route found breaks a restriction for this vehicle.');
        }

        $explainer = new RouteExplainer($unitSystem);
        $limits = $this->provider->vehicleLimits($request);
        $recommended = self::recommendedIndex($options, $request->vehicleType);
        $present = fn (array $option, int $index): array => $this->present($option, $options[0], count($options), $request, $limits, $explainer, $unitSystem)
            + ['recommended' => $index === $recommended];

        return [
            'provider' => $this->provider->name(),
            'cached' => $cached,
            'unit_system' => $unitSystem,
            'vehicle' => ['id' => (int) $vehicle['id'], 'name' => (string) $vehicle['name'], 'type' => $request->vehicleType],
            'notices' => VehicleType::isLarge($request->vehicleType) ? [self::CLEARANCE_NOTICE] : [],
            'options' => array_map($present, $options, array_keys($options)),
        ];
    }

    /**
     * The option to preselect: Vehicle-Friendly for an RV, truck or semi, where grades matter
     * most, and Fastest for everything else. Falls back to the fastest (always first) when no
     * option carries the label, as when there is one route or grades went unmeasured.
     *
     * @param list<array> $options ranked options, each with its labels
     */
    public static function recommendedIndex(array $options, string $vehicleType): int
    {
        $wanted = VehicleType::isLarge($vehicleType) ? RouteRanker::VEHICLE_FRIENDLY : RouteRanker::FASTEST;

        foreach ($options as $index => $option) {
            if (in_array($wanted, $option['labels'], true)) {
                return $index;
            }
        }

        return 0;
    }

    /**
     * One route for a vehicle already under way, to the same destination with the same vehicle
     * and preferences as the drive it belongs to. No alternates, no elevation, no cache: the
     * driver needs it now, and it is never asked for twice from the same spot.
     *
     * If no road nearby points along $heading (a car park, a stop at a junction), it is asked
     * again without the heading rather than failing.
     *
     * @param array{lat: float, lng: float} $position
     * @param array{lat: float, lng: float} $destination
     * @param array $preferences the preferences the drive started with
     * @return array{route: RouteResult, notices: list<string>}
     * @throws RoutingException
     */
    public function reroute(array $position, ?float $heading, array $destination, array $vehicle, array $preferences, string $unitSystem): array
    {
        $request = RouteRequest::forVehicle($position, $destination, $vehicle, $preferences, $unitSystem)
            ->rerouteFrom((float) $position['lat'], (float) $position['lng'], $heading);

        try {
            $routes = $this->provider->route($request);
        } catch (RoutingException $exception) {
            if ($heading === null || $exception->reason !== RoutingException::NO_ROUTE) {
                throw $exception;
            }

            $routes = $this->provider->route($request->rerouteFrom($request->originLat, $request->originLng, null));
        }

        $passable = array_values(array_filter($routes, static fn (RouteResult $route): bool => $route->violations === []));

        if ($passable === []) {
            throw RoutingException::noRoute('Every route found breaks a restriction for this vehicle.');
        }

        return [
            'route' => $passable[0],
            'notices' => VehicleType::isLarge($request->vehicleType) ? [self::CLEARANCE_NOTICE] : [],
        ];
    }

    /** @return array{0: list<array{route: RouteResult, elevation: array}>, 1: bool} candidates, and whether they came from the cache */
    private function candidates(int $userId, RouteRequest $request): array
    {
        $key = hash('sha256', self::CACHE_VERSION . '|' . $this->provider->name() . '|' . $request->fingerprint());
        $cached = RouteCache::get($userId, $key);

        if ($cached !== null && isset($cached['candidates']) && is_array($cached['candidates'])) {
            return [array_map(static fn (array $candidate): array => [
                'route' => RouteResult::fromArray($candidate['route']),
                'elevation' => $candidate['elevation'],
            ], $cached['candidates']), true];
        }

        $analyzer = new ElevationAnalyzer($this->provider);
        $candidates = [];

        foreach ($this->provider->route($request) as $route) {
            $candidates[] = ['route' => $route, 'elevation' => $analyzer->analyze($route)];
        }

        if ($candidates === []) {
            throw RoutingException::noRoute();
        }

        // A failed elevation fetch is most likely a passing outage: not worth keeping.
        $reasons = array_map(static fn (array $candidate): ?string => $candidate['elevation']['unavailable_reason'], $candidates);

        if (!in_array(ElevationAnalyzer::UNAVAILABLE_FETCH_FAILED, $reasons, true)) {
            RouteCache::put($userId, $key, [
                'candidates' => array_map(static fn (array $candidate): array => [
                    'route' => $candidate['route']->toArray(),
                    'elevation' => $candidate['elevation'],
                ], $candidates),
            ], (int) Env::get('ROUTING_CACHE_TTL_MINUTES', 10));
        }

        return [$candidates, false];
    }

    private function present(array $option, array $fastest, int $count, RouteRequest $request, array $limits, RouteExplainer $explainer, string $unitSystem): array
    {
        $route = $option['route'];
        $elevation = $option['elevation'];
        $explanation = $explainer->explain($option, $fastest, $count, $request, $limits);
        $slower = $route->durationS - $fastest['route']->durationS;

        return [
            'label' => $option['labels'][0],
            'labels' => $option['labels'],
            'title' => implode(' · ', array_map(static fn (string $label): string => RouteRanker::LABELS[$label], $option['labels'])),
            'classification' => $option['classification'],
            'summary' => [
                'distance_m' => $route->distanceM,
                'duration_s' => $route->durationS,
                'has_toll' => $route->hasToll,
                'has_highway' => $route->hasHighway,
                'has_ferry' => $route->hasFerry,
                'has_time_restrictions' => $route->hasTimeRestrictions,
            ],
            // The same figures, worded in the user's units, for the comparison cards.
            'display' => [
                'distance' => Units::formatDistance($route->distanceM, $unitSystem),
                'duration' => Units::formatDuration($route->durationS),
                'vs_fastest' => $slower >= RouteExplainer::SAME_TIME_S ? '+' . Units::formatDuration($slower) : null,
                'max_grade' => $elevation['available'] ? RouteExplainer::percent((float) $elevation['max_grade_pct']) : null,
                'total_climb' => $elevation['available'] ? Units::formatElevation((float) $elevation['total_climb_m'], $unitSystem) : null,
                'highest' => $elevation['available'] ? Units::formatElevation((float) $elevation['max_elevation_m'], $unitSystem) : null,
                'lowest' => $elevation['available'] ? Units::formatElevation((float) $elevation['min_elevation_m'], $unitSystem) : null,
            ],
            'polyline' => $route->polyline,
            'polyline_precision' => Polyline::PRECISION,
            // For navigation and saved routes; POST /api/routes leaves them out of its answer.
            'maneuvers' => array_map(static fn (Maneuver $maneuver): array => $maneuver->toArray(), $route->maneuvers),
            'elevation' => $elevation,
            'ranking' => ['grade_penalty_s' => $option['grade_penalty_s'], 'score_s' => $option['score_s']],
            'warnings' => array_column($explanation['warnings'], 'text'),
            'explanation' => $explanation['text'],
            'reasons' => array_map(static fn (array $reason): array => ['code' => $reason['code'], 'text' => $reason['text']], $explanation['reasons']),
        ];
    }
}
