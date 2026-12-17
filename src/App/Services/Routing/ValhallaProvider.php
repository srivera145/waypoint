<?php

namespace Keel\App\Services\Routing;

use Keel\App\Services\Units;
use Keel\Core\Env;

/**
 * Routes through a self-hosted Valhalla server (docker/valhalla). The server's address and
 * timeouts come from VALHALLA_URL, VALHALLA_CONNECT_TIMEOUT and VALHALLA_TIMEOUT.
 *
 * The request body states only what Waypoint decided: a preference that is off leaves the
 * matching costing option out, so Valhalla's own default applies.
 */
class ValhallaProvider implements RoutingProvider
{
    public const NAME = 'valhalla';

    /** Waypoint vehicle type => Valhalla costing model. */
    public const COSTING = [
        'car' => 'auto',
        'suv' => 'auto',
        'pickup' => 'auto',
        'rv' => 'truck',
        'truck' => 'truck',
        'truck_trailer' => 'truck',
        'motorcycle' => 'motorcycle',
        'bicycle' => 'bicycle',
        'walking' => 'pedestrian',
    ];

    /** Costing models with use_tolls, use_highways and maneuver_penalty. */
    private const MOTOR_COSTINGS = ['auto', 'truck', 'motorcycle'];

    /** Costing models with use_hills, which avoid_mountains turns down. */
    private const HILL_COSTINGS = ['bicycle', 'pedestrian'];

    /** Valhalla reads every use_* option from 0 (avoid) to 1 (prefer); 0.5 is no preference. */
    private const AVOID = 0.0;

    /** "Easy": a little less highway than Valhalla's 0.5, and turns cost 15 s instead of 5 s. */
    private const EASY_USE_HIGHWAYS = 0.4;
    private const EASY_MANEUVER_PENALTY_S = 15;

    /**
     * How far, in degrees either side, a rerouted vehicle's road may point from its heading.
     * Wide enough for a curve or a noisy compass, narrow enough to rule out the other way.
     */
    public const HEADING_TOLERANCE = 45;

    /** Valhalla's maneuver type numbers (odin/maneuver.h) => Maneuver::TYPES. Transit and indoor types become 'other'. */
    private const MANEUVER_TYPES = [
        1 => 'start', 2 => 'start_right', 3 => 'start_left',
        4 => 'destination', 5 => 'destination_right', 6 => 'destination_left',
        7 => 'becomes', 8 => 'continue',
        9 => 'slight_right', 10 => 'right', 11 => 'sharp_right', 12 => 'uturn_right',
        13 => 'uturn_left', 14 => 'sharp_left', 15 => 'left', 16 => 'slight_left',
        17 => 'ramp_straight', 18 => 'ramp_right', 19 => 'ramp_left',
        20 => 'exit_right', 21 => 'exit_left',
        22 => 'stay_straight', 23 => 'stay_right', 24 => 'stay_left',
        25 => 'merge', 26 => 'roundabout_enter', 27 => 'roundabout_exit',
        28 => 'ferry_enter', 29 => 'ferry_exit',
        37 => 'merge_right', 38 => 'merge_left',
    ];

    /** The longest piece of a route sent to /trace_attributes at once (see pieces()). */
    private const TRACE_PIECE_M = 400000.0;
    private const TRACE_PIECE_POINTS = 8000;

    /** Above this, km/h, a "limit" is not a posted one (Valhalla's unrestricted autobahn is 255). */
    private const MAX_SPEED_LIMIT_KPH = 200;

    /** Metres in one of the unit Valhalla was asked to measure in. */
    private const METRES_PER_UNIT = ['miles' => 1609.344, 'kilometers' => 1000.0];

    /** Valhalla error codes that mean "no route for these points", each with what to tell the user. */
    private const NO_ROUTE_ERRORS = [
        154 => 'Those points are too far apart for one route. Try adding a stop in between.',
        166 => 'Those points are too far apart for one route. Try adding a stop in between.',
        170 => 'No road connects those two points.',
        171 => 'One of those points is not near a road this vehicle can use.',
        172 => 'One of those points is not near a road this vehicle can use.',
        441 => 'No route was found between those points for this vehicle.',
        442 => 'No route was found between those points for this vehicle.',
    ];

    private string $baseUrl;

    /** @var \Closure(string $url, string $body, int $connectTimeoutS, int $timeoutS): array{status: int, body: ?string, error: string} */
    private \Closure $transport;

    /** True when requests go out over curl here (accessPaths() then runs several at once). */
    private bool $defaultTransport;

    /**
     * @param ?\Closure $transport sends one POST; tests pass a fake. Returns the HTTP status, the
     *        body (null when nothing came back) and a transport error ('' on success).
     */
    public function __construct(
        string $baseUrl,
        private int $connectTimeoutS = 3,
        private int $timeoutS = 20,
        ?\Closure $transport = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->defaultTransport = $transport === null;
        $this->transport = $transport ?? $this->curl(...);
    }

    public static function fromEnv(): self
    {
        $url = trim((string) Env::get('VALHALLA_URL', ''));

        if ($url === '') {
            error_log('[Keel] Routing: VALHALLA_URL is not set.');
            throw RoutingException::notConfigured();
        }

        return new self(
            $url,
            max(1, (int) Env::get('VALHALLA_CONNECT_TIMEOUT', 3)),
            max(1, (int) Env::get('VALHALLA_TIMEOUT', 20)),
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public static function costingFor(string $vehicleType): string
    {
        return self::COSTING[$vehicleType] ?? self::COSTING['car'];
    }

    public function route(RouteRequest $request): array
    {
        $body = $this->routeBody($request);
        $response = $this->post('/route', $body);
        $trips = [$response['trip'] ?? null];

        foreach ((array) ($response['alternates'] ?? []) as $alternate) {
            $trips[] = is_array($alternate) ? ($alternate['trip'] ?? null) : null;
        }

        $metresPerUnit = self::METRES_PER_UNIT[$body['units']];

        return array_map(fn (mixed $trip): RouteResult => $this->routeFromTrip($trip, $metresPerUnit), $trips);
    }

    public function vehicleLimits(RouteRequest $request): array
    {
        $limits = match (self::costingFor($request->vehicleType)) {
            'truck' => [
                'height_m' => $request->heightM,
                'width_m' => $request->widthM,
                'length_m' => $request->lengthM,
                'weight_kg' => $request->weightKg,
                'axle_load_kg' => $request->axleLoadKg,
            ],
            'auto' => ['height_m' => $request->heightM, 'width_m' => $request->widthM],
            default => [],
        };

        return array_filter($limits, static fn (?float $value): bool => $value !== null);
    }

    public function elevation(string $polyline, float $sampleSpacingM = 50.0): ElevationProfile
    {
        $response = $this->post('/height', [
            'encoded_polyline' => $polyline,
            'shape_format' => 'polyline6',
            'range' => true,
            'resample_distance' => $sampleSpacingM,
            'height_precision' => 1,
        ]);

        $rows = $response['range_height'] ?? null;

        if (!is_array($rows) || count($rows) < 2) {
            $this->logFailure('Valhalla /height response had no range_height', ['rows' => is_array($rows) ? count($rows) : null]);
            throw RoutingException::unavailable();
        }

        $samples = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row[0]) || !is_numeric($row[0])) {
                throw RoutingException::unavailable();
            }

            $samples[] = [(float) $row[0], isset($row[1]) && is_numeric($row[1]) ? (float) $row[1] : null];
        }

        return new ElevationProfile($samples, $sampleSpacingM);
    }

    /** The /route body for a request. Public so tests can inspect exactly what is sent. */
    public function routeBody(RouteRequest $request): array
    {
        $costing = self::costingFor($request->vehicleType);
        $origin = ['lat' => $request->originLat, 'lon' => $request->originLng];

        if ($request->originHeading !== null) {
            $origin['heading'] = (int) round(fmod(fmod($request->originHeading, 360) + 360, 360)) % 360;
            $origin['heading_tolerance'] = self::HEADING_TOLERANCE;
        }

        return [
            'locations' => [
                $origin,
                ['lat' => $request->destinationLat, 'lon' => $request->destinationLng],
            ],
            'costing' => $costing,
            'costing_options' => [$costing => (object) $this->costingOptions($costing, $request)],
            'alternates' => $request->alternates,
            // Instruction text says distances in these units ("Continue for 2 miles.").
            'units' => $request->unitSystem === Units::METRIC ? 'kilometers' : 'miles',
            'language' => $request->language,
            'directions_type' => 'instructions',
        ];
    }

    private function costingOptions(string $costing, RouteRequest $request): array
    {
        $options = [];

        if ($costing === 'truck') {
            // Valhalla takes metres and metric tons.
            $options += array_filter([
                'height' => $request->heightM,
                'width' => $request->widthM,
                'length' => $request->lengthM,
                'weight' => $request->weightKg === null ? null : round($request->weightKg / 1000, 2),
                'axle_load' => $request->axleLoadKg === null ? null : round($request->axleLoadKg / 1000, 2),
                'axle_count' => $request->axleCount,
            ], static fn (mixed $value): bool => $value !== null);
        } elseif ($costing === 'auto') {
            // Auto costing checks height and width limits too; a pickup with a camper is tall.
            $options += array_filter(['height' => $request->heightM, 'width' => $request->widthM], static fn (mixed $value): bool => $value !== null);
        }

        if (in_array($costing, self::MOTOR_COSTINGS, true)) {
            if ($request->avoidTolls) {
                $options['use_tolls'] = self::AVOID;
            }

            if ($request->avoidHighways) {
                $options['use_highways'] = self::AVOID;
            } elseif ($request->personality === 'easy') {
                $options['use_highways'] = self::EASY_USE_HIGHWAYS;
            }

            if ($request->personality === 'easy') {
                $options['maneuver_penalty'] = self::EASY_MANEUVER_PENALTY_S;
            }
        }

        if ($request->avoidFerries) {
            $options['use_ferry'] = self::AVOID;
        }

        if ($request->avoidMountains && in_array($costing, self::HILL_COSTINGS, true)) {
            $options['use_hills'] = self::AVOID;
        }

        return $options;
    }

    private function routeFromTrip(mixed $trip, float $metresPerUnit): RouteResult
    {
        $summary = is_array($trip) ? ($trip['summary'] ?? null) : null;
        $legs = is_array($trip) ? ($trip['legs'] ?? null) : null;

        if (!is_array($summary) || !is_array($legs) || $legs === [] || !isset($summary['length'], $summary['time'])) {
            $this->logFailure('Valhalla /route trip was missing its summary or legs', []);
            throw RoutingException::unavailable();
        }

        try {
            $points = [];
            $maneuvers = [];

            foreach ($legs as $legIndex => $leg) {
                $legPoints = Polyline::decode((string) ($leg['shape'] ?? ''));
                // Where this leg's shape index 0 lands in the joined line.
                $offset = count($points);

                // Each leg starts where the last one ended; keep that point once.
                if ($points !== [] && $legPoints !== [] && $legPoints[0] === $points[count($points) - 1]) {
                    array_shift($legPoints);
                    $offset--;
                }

                array_push($points, ...$legPoints);

                foreach ((array) ($leg['maneuvers'] ?? []) as $maneuver) {
                    $type = self::MANEUVER_TYPES[(int) ($maneuver['type'] ?? 0)] ?? 'other';

                    // A stop between legs is "arrive" then "start" again; a driver hears neither.
                    $isLastLeg = $legIndex === count($legs) - 1;
                    if ((!$isLastLeg && str_starts_with($type, 'destination')) || ($legIndex > 0 && str_starts_with($type, 'start'))) {
                        continue;
                    }

                    $maneuvers[] = $this->maneuver($maneuver, $type, $offset, $metresPerUnit);
                }
            }
        } catch (\InvalidArgumentException $exception) {
            $this->logFailure('Valhalla returned an undecodable shape', ['error' => $exception->getMessage()]);
            throw RoutingException::unavailable(previous: $exception);
        }

        if (count($points) < 2) {
            $this->logFailure('Valhalla returned a route with fewer than two shape points', []);
            throw RoutingException::unavailable();
        }

        $warnings = [];
        foreach ((array) ($trip['warnings'] ?? []) as $warning) {
            $text = trim((string) (is_array($warning) ? ($warning['text'] ?? '') : $warning));

            if ($text !== '') {
                $warnings[] = $text;
            }
        }

        return new RouteResult(
            polyline: count($legs) === 1 ? (string) $legs[0]['shape'] : Polyline::encode($points),
            distanceM: round((float) $summary['length'] * $metresPerUnit, 1),
            durationS: (float) $summary['time'],
            hasToll: (bool) ($summary['has_toll'] ?? false),
            hasHighway: (bool) ($summary['has_highway'] ?? false),
            hasFerry: (bool) ($summary['has_ferry'] ?? false),
            hasTimeRestrictions: (bool) ($summary['has_time_restrictions'] ?? false),
            warnings: $warnings,
            maneuvers: $maneuvers,
        );
    }

    /** One Valhalla maneuver as a Maneuver, its shape indexes moved by $offset into the joined line. */
    private function maneuver(array $maneuver, string $type, int $offset, float $metresPerUnit): Maneuver
    {
        $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $exitCount = $maneuver['roundabout_exit_count'] ?? null;

        return new Maneuver(
            type: $type,
            instruction: $text($maneuver['instruction'] ?? null) ?? '',
            verbalAlert: $text($maneuver['verbal_transition_alert_instruction'] ?? null),
            verbalPre: $text($maneuver['verbal_pre_transition_instruction'] ?? null),
            verbalPost: $text($maneuver['verbal_post_transition_instruction'] ?? null),
            streetNames: array_values(array_map('strval', (array) ($maneuver['street_names'] ?? []))),
            lengthM: round((float) ($maneuver['length'] ?? 0) * $metresPerUnit, 1),
            timeS: (float) ($maneuver['time'] ?? 0),
            beginShapeIndex: $offset + (int) ($maneuver['begin_shape_index'] ?? 0),
            endShapeIndex: $offset + (int) ($maneuver['end_shape_index'] ?? 0),
            roundaboutExitCount: is_numeric($exitCount) ? (int) $exitCount : null,
        );
    }

    public function speedLimits(string $polyline, string $vehicleType): array
    {
        $costing = self::costingFor($vehicleType);

        if (!in_array($costing, self::MOTOR_COSTINGS, true)) {
            return [];
        }

        try {
            $points = Polyline::decode($polyline);
        } catch (\InvalidArgumentException) {
            return [];
        }

        $spans = [];

        foreach (self::pieces($points) as [$first, $last]) {
            $piece = array_slice($points, $first, $last - $first + 1);
            [$status, $decoded] = $this->send('/trace_attributes', [
                'encoded_polyline' => Polyline::encode($piece),
                // The route came from these roads: walk its edges rather than map-match it.
                'shape_match' => 'edge_walk',
                'costing' => $costing,
                'units' => 'kilometers',
                'filters' => ['attributes' => ['edge.speed_limit', 'edge.begin_shape_index', 'edge.end_shape_index', 'shape'], 'action' => 'include'],
            ]);

            if ($status >= 500) {
                $this->logFailure('Valhalla /trace_attributes failed', ['status' => $status]);
                throw RoutingException::unavailable();
            }

            // The edges' indexes are into Valhalla's copy of the piece, which must be its points.
            $edges = $status === 200 && is_array($decoded) ? ($decoded['edges'] ?? null) : null;
            $indexes = null;

            if (is_array($edges) && is_string($decoded['shape'] ?? null)) {
                try {
                    $indexes = self::echoedIndexes($piece, Polyline::decode($decoded['shape']));
                } catch (\InvalidArgumentException) {
                    $indexes = null;
                }
            }

            if ($indexes === null) {
                // A piece that doesn't follow today's roads exactly (a route planned before the
                // map data changed, say) goes without limits; the rest of the route doesn't.
                $this->logFailure('Valhalla /trace_attributes refused part of a route', [
                    'status' => $status,
                    'error_code' => is_array($decoded) ? ($decoded['error_code'] ?? null) : null,
                    'points' => count($piece),
                ]);
                continue;
            }

            foreach ($edges as $edge) {
                $limit = is_array($edge) ? ($edge['speed_limit'] ?? null) : null;
                $begin = is_array($edge) ? ($edge['begin_shape_index'] ?? null) : null;
                $end = is_array($edge) ? ($edge['end_shape_index'] ?? null) : null;

                // Unknown, "unlimited" (a string) or not a real posted limit: no sign.
                if (!is_int($limit) || $limit < 1 || $limit > self::MAX_SPEED_LIMIT_KPH || !isset($indexes[$begin], $indexes[$end])) {
                    continue;
                }

                $from = $first + $indexes[$begin];
                $to = $first + $indexes[$end];

                if ($to <= $from) {
                    continue;
                }

                $previous = count($spans) - 1;

                if ($previous >= 0 && $spans[$previous][1] === $from && $spans[$previous][2] === $limit) {
                    $spans[$previous][1] = $to;
                } else {
                    $spans[] = [$from, $to, $limit];
                }
            }
        }

        return $spans;
    }

    /**
     * Where a route is cut for /trace_attributes, which refuses a shape over 1,000 km or 16,000
     * points: pieces well under both, each starting at the point where the last one ended.
     *
     * @param list<array{0: float, 1: float}> $points
     * @return list<array{0: int, 1: int}> each piece's first and last point index
     */
    private static function pieces(array $points): array
    {
        $pieces = [];
        $last = count($points) - 1;
        $first = 0;

        while ($first < $last) {
            $end = $first;
            $length = 0.0;

            while ($end < $last && $end - $first < self::TRACE_PIECE_POINTS && $length < self::TRACE_PIECE_M) {
                $length += self::metresBetween($points[$end], $points[$end + 1]);
                $end++;
            }

            $pieces[] = [$first, $end];
            $first = $end;
        }

        return $pieces;
    }

    /**
     * Where each point of Valhalla's copy of a piece is in the piece. The copy is the same
     * points, but Valhalla may repeat one (it doubles the last point when a piece ends exactly
     * on a road's end) or drop a repeat the piece had.
     *
     * @param list<array{0: float, 1: float}> $piece
     * @param list<array{0: float, 1: float}> $echoed
     * @return ?list<int> null when the copy is not the piece
     */
    private static function echoedIndexes(array $piece, array $echoed): ?array
    {
        $key = static fn (array $point): string => sprintf('%d,%d', round($point[0] * 1e6), round($point[1] * 1e6));
        $keys = array_map($key, $piece);
        $count = count($keys);
        $indexes = [];
        $next = 0;

        foreach ($echoed as $point) {
            $at = $key($point);

            // A repeat in the piece that the copy dropped.
            while ($next > 0 && $next < $count && $keys[$next] === $keys[$next - 1] && $keys[$next] !== $at) {
                $next++;
            }

            if ($next < $count && $keys[$next] === $at) {
                $indexes[] = $next++;
            } elseif ($next > 0 && $keys[$next - 1] === $at) {
                $indexes[] = $next - 1;
            } else {
                return null;
            }
        }

        while ($next > 0 && $next < $count && $keys[$next] === $keys[$next - 1]) {
            $next++;
        }

        return $next === $count ? $indexes : null;
    }

    /** Great-circle metres between two [lat, lng] points. */
    private static function metresBetween(array $a, array $b): float
    {
        $rad = M_PI / 180;
        $h = sin(($b[0] - $a[0]) * $rad / 2) ** 2 + cos($a[0] * $rad) * cos($b[0] * $rad) * sin(($b[1] - $a[1]) * $rad / 2) ** 2;

        return 2 * 6371008.8 * asin(min(1.0, sqrt($h)));
    }

    /**
     * How many /route requests accessPaths() keeps in flight at once. One: the Windows build of
     * valhalla_service crashed on four rest area checks arriving together (2026-12-15).
     */
    private const ACCESS_CONCURRENCY = 1;

    public function accessPaths(array $requests): array
    {
        $bodies = [];

        foreach ($requests as $key => $request) {
            $bodies[$key] = self::accessBody($request);
        }

        $answers = [];
        $unreachable = 0;

        foreach ($this->sendMany('/route', $bodies) as $key => [$status, $decoded]) {
            if ($status === 0) {
                $unreachable++;
                $answers[$key] = null;
                continue;
            }

            $answers[$key] = $status === 200 && is_array($decoded) ? self::accessPath($decoded) : null;
        }

        if ($bodies !== [] && $unreachable === count($bodies)) {
            $this->logFailure('Valhalla unreachable for rest area checks', ['requests' => count($bodies)]);
            throw RoutingException::unavailable();
        }

        return $answers;
    }

    /**
     * One rest area check as a Valhalla /route body: the two route points keep the route's
     * heading (so they sit on its carriageway), and the rest area may only be joined on a road
     * below a ramp's class, within its radius, passed through without a U-turn.
     */
    public static function accessBody(array $request): array
    {
        $point = static fn (array $at, array $extra): array => ['lat' => round((float) $at['lat'], 6), 'lon' => round((float) $at['lng'], 6)] + $extra;

        return [
            'locations' => [
                $point($request['from'], ['type' => 'break', 'heading' => (int) round(fmod((float) $request['from']['heading'] + 360, 360)), 'heading_tolerance' => self::HEADING_TOLERANCE]),
                $point($request['via'], [
                    'type' => 'through',
                    'radius' => (int) round((float) $request['via']['radius_m']),
                    'search_filter' => ['max_road_class' => 'service_other', 'exclude_ramp' => true],
                ]),
                $point($request['to'], ['type' => 'break', 'heading' => (int) round(fmod((float) $request['to']['heading'] + 360, 360)), 'heading_tolerance' => self::HEADING_TOLERANCE]),
            ],
            'costing' => 'auto',
            'units' => 'kilometers',
            'directions_type' => 'none',
        ];
    }

    /** @return ?array{length_m: float, points: list<array{0: float, 1: float}>} */
    private static function accessPath(array $decoded): ?array
    {
        $legs = $decoded['trip']['legs'] ?? null;

        if (!is_array($legs) || $legs === []) {
            return null;
        }

        $length = 0.0;
        $points = [];

        foreach ($legs as $leg) {
            if (!is_array($leg) || !is_string($leg['shape'] ?? null)) {
                return null;
            }

            $length += (float) ($leg['summary']['length'] ?? 0) * 1000;

            try {
                $points = [...$points, ...Polyline::decode($leg['shape'])];
            } catch (\InvalidArgumentException) {
                return null;
            }
        }

        return $points === [] ? null : ['length_m' => round($length, 1), 'points' => $points];
    }

    /**
     * POSTs each body to $path, a few at a time, and gives back [status, decoded body] for each,
     * keyed like $bodies; status 0 when nothing came back. Through the injected transport
     * (tests), one after another.
     *
     * @return array<string|int, array{0: int, 1: mixed}>
     */
    private function sendMany(string $path, array $bodies): array
    {
        $results = [];

        if (!$this->defaultTransport) {
            foreach ($bodies as $key => $body) {
                $result = ($this->transport)($this->baseUrl . $path, (string) json_encode($body, JSON_PRESERVE_ZERO_FRACTION), $this->connectTimeoutS, $this->timeoutS);
                $raw = $result['body'] ?? null;
                $results[$key] = is_string($raw) && ($result['error'] ?? '') === '' ? [(int) ($result['status'] ?? 0), json_decode($raw, true)] : [0, null];
            }

            return $results;
        }

        $multi = curl_multi_init();
        $queue = $bodies;
        $handles = [];

        $add = function () use (&$queue, &$handles, $multi, $path): void {
            while (count($handles) < self::ACCESS_CONCURRENCY && $queue !== []) {
                $key = array_key_first($queue);
                $body = $queue[$key];
                unset($queue[$key]);
                $handle = curl_init($this->baseUrl . $path);
                curl_setopt_array($handle, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode($body, JSON_PRESERVE_ZERO_FRACTION),
                    CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutS,
                    CURLOPT_TIMEOUT => $this->timeoutS,
                ]);
                curl_multi_add_handle($multi, $handle);
                $handles[(int) $handle] = [$key, $handle];
            }
        };

        $add();

        do {
            curl_multi_exec($multi, $running);

            while (($info = curl_multi_info_read($multi)) !== false) {
                [$key, $handle] = $handles[(int) $info['handle']];
                unset($handles[(int) $info['handle']]);
                $body = curl_multi_getcontent($handle);
                $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
                $results[$key] = $info['result'] === CURLE_OK && is_string($body) ? [$status, json_decode($body, true)] : [0, null];
                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
                $add();
                $running = $running || $handles !== [];
            }

            if ($running) {
                curl_multi_select($multi, 0.2);
            }
        } while ($running || $handles !== []);

        curl_multi_close($multi);

        $ordered = [];

        foreach (array_keys($bodies) as $key) {
            $ordered[$key] = $results[$key] ?? [0, null];
        }

        return $ordered;
    }

    private function post(string $path, array $body): array
    {
        [$status, $decoded, $raw] = $this->send($path, $body);

        if ($status === 200 && is_array($decoded)) {
            return $decoded;
        }

        $code = is_array($decoded) ? (int) ($decoded['error_code'] ?? 0) : 0;

        if ($status >= 400 && $status < 500 && isset(self::NO_ROUTE_ERRORS[$code])) {
            throw RoutingException::noRoute(self::NO_ROUTE_ERRORS[$code]);
        }

        $this->logFailure('Valhalla returned an error', [
            'path' => $path,
            'status' => $status,
            'error_code' => $code,
            'error' => is_array($decoded) ? ($decoded['error'] ?? null) : substr($raw, 0, 200),
        ]);

        throw RoutingException::unavailable();
    }

    /**
     * One POST: its HTTP status, decoded body and raw body.
     *
     * @return array{0: int, 1: mixed, 2: string}
     * @throws RoutingException when nothing came back (unreachable, timed out)
     */
    private function send(string $path, array $body): array
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        if ($json === false) {
            throw RoutingException::unavailable();
        }

        $result = ($this->transport)($this->baseUrl . $path, $json, $this->connectTimeoutS, $this->timeoutS);
        $status = (int) ($result['status'] ?? 0);
        $raw = $result['body'] ?? null;

        if (!is_string($raw) || ($result['error'] ?? '') !== '') {
            $this->logFailure('Valhalla request failed', ['path' => $path, 'status' => $status, 'error' => $result['error'] ?? '']);
            throw RoutingException::unavailable();
        }

        return [$status, json_decode($raw, true), $raw];
    }

    /** @return array{status: int, body: ?string, error: string} */
    private function curl(string $url, string $body, int $connectTimeoutS, int $timeoutS): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutS,
            CURLOPT_TIMEOUT => $timeoutS,
        ]);

        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        return ['status' => $status, 'body' => is_string($response) ? $response : null, 'error' => $error];
    }

    private function logFailure(string $message, array $context): void
    {
        error_log('[Keel] Routing: ' . $message . ': ' . json_encode($context));
    }
}
