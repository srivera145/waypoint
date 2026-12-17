<?php

namespace Keel\App\Services\Routing;

/**
 * A routing engine. Valhalla is the one Waypoint runs today; a commercial truck-routing API
 * (HERE, TomTom) can replace it by implementing this and being named in ROUTING_PROVIDER.
 */
interface RoutingProvider
{
    /** A short stable name, stored with saved routes and part of the cache key. */
    public function name(): string;

    /**
     * The route plus any alternates, best first as the engine ranks them.
     *
     * @return list<RouteResult> never empty
     * @throws RoutingException when the engine is unreachable or finds no route
     */
    public function route(RouteRequest $request): array;

    /**
     * The vehicle dimensions this provider routes $request with, metric, keyed height_m,
     * width_m, length_m, weight_kg and axle_load_kg; only those it actually applies.
     *
     * @return array<string, float>
     */
    public function vehicleLimits(RouteRequest $request): array;

    /**
     * Heights along an encoded polyline (precision 6), sampled every $sampleSpacingM metres.
     *
     * @throws RoutingException when the engine is unreachable or the shape is refused
     */
    public function elevation(string $polyline, float $sampleSpacingM = 50.0): ElevationProfile;

    /**
     * Posted speed limits along a route's encoded polyline (precision 6), as [from, to, km/h]
     * spans where from and to are indexes of the polyline's points. Stretches whose limit is
     * unknown are left out, and so is everything for a vehicle that isn't a motor vehicle.
     *
     * @return list<array{0: int, 1: int, 2: int}> in route order
     * @throws RoutingException when the engine is unreachable
     */
    public function speedLimits(string $polyline, string $vehicleType): array;

    /**
     * Road paths for checking which direction of travel a rest area serves. For each request,
     * the shortest drivable path (by car) from `from` (a point on the route, travelling at
     * `heading` degrees) through `via` (the rest area, joined only on a minor road within
     * `radius_m` of it: a service road or smaller, never a ramp or the highway itself) to `to`
     * (further along the route, at its heading), without turning around at `via`. Null for a
     * request with no such path: nothing to join near `via`, or no route at all.
     *
     * @param array<string|int, array{from: array{lat: float, lng: float, heading: float}, via: array{lat: float, lng: float, radius_m: float}, to: array{lat: float, lng: float, heading: float}}> $requests
     * @return array<string|int, ?array{length_m: float, points: list<array{0: float, 1: float}>}> keyed like $requests
     * @throws RoutingException when the engine is unreachable
     */
    public function accessPaths(array $requests): array;
}
