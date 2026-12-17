<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Models\RoutePreference;
use Keel\App\Services\Routing\Polyline;
use Keel\App\Services\Routing\RouteRequest;
use Keel\App\Services\Routing\RoutingException;
use Keel\App\Services\Routing\ValhallaProvider;
use PHPUnit\Framework\TestCase;

class ValhallaProviderTest extends TestCase
{
    private const SLC = ['lat' => 40.7608, 'lng' => -111.891];
    private const PARK_CITY = ['lat' => 40.6461, 'lng' => -111.498];

    /** @var list<array{url: string, body: array}> */
    private array $sent = [];

    private string|false $errorLog = false;

    protected function setUp(): void
    {
        // The provider logs every failure; the failures here are on purpose.
        $this->errorLog = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
    }

    private function vehicle(string $type, array $overrides = []): array
    {
        return $overrides + [
            'id' => 1,
            'type' => $type,
            'length_m' => '10.700',
            'width_m' => '2.600',
            'height_m' => '3.800',
            'weight_kg' => '10000.00',
            'axle_count' => 2,
            'axle_load_kg' => '6500.00',
            'has_trailer' => 0,
            'trailer_length_m' => null,
            'trailer_weight_kg' => null,
        ];
    }

    private function request(array $vehicle, array $preferences = [], string $unitSystem = 'metric'): RouteRequest
    {
        return RouteRequest::forVehicle(self::SLC, self::PARK_CITY, $vehicle, $preferences + RoutePreference::DEFAULTS, $unitSystem);
    }

    /** A provider whose transport records each request body and answers with $responses in turn. */
    private function provider(array ...$responses): ValhallaProvider
    {
        return new ValhallaProvider('http://valhalla.test:8002/', 3, 20, function (string $url, string $body) use (&$responses): array {
            $this->sent[] = ['url' => $url, 'body' => json_decode($body, true, flags: JSON_THROW_ON_ERROR)];

            return array_shift($responses) ?? ['status' => 0, 'body' => null, 'error' => 'no response queued'];
        });
    }

    private function ok(array $json): array
    {
        return ['status' => 200, 'body' => json_encode($json), 'error' => ''];
    }

    private function trip(float $km, float $seconds, array $summary = []): array
    {
        return [
            'legs' => [['shape' => Polyline::encode([[40.7608, -111.891], [40.70, -111.70], [40.6461, -111.498]])]],
            'summary' => $summary + ['length' => $km, 'time' => $seconds, 'has_toll' => false, 'has_highway' => true, 'has_ferry' => false, 'has_time_restrictions' => false],
        ];
    }

    /** What actually went over the wire to /route, decoded. */
    private function sentRouteBody(RouteRequest $request): array
    {
        $this->sent = [];
        $this->provider($this->ok(['trip' => $this->trip(53.3, 2157)]))->route($request);

        self::assertSame('http://valhalla.test:8002/route', $this->sent[0]['url']);

        return $this->sent[0]['body'];
    }

    public function testRvAtFourPointSixMetresSendsTruckCostingWithThatHeight(): void
    {
        $body = $this->sentRouteBody($this->request($this->vehicle('rv', ['height_m' => '4.600'])));

        self::assertSame('truck', $body['costing']);
        self::assertSame(4.6, $body['costing_options']['truck']['height']);
        self::assertSame(2.6, $body['costing_options']['truck']['width']);
        self::assertSame(10.7, $body['costing_options']['truck']['length']);
        self::assertSame(10.0, $body['costing_options']['truck']['weight'], 'Valhalla takes metric tons.');
        self::assertSame(6.5, $body['costing_options']['truck']['axle_load']);
        self::assertSame(2, $body['costing_options']['truck']['axle_count']);
        self::assertSame(2, $body['alternates']);
        self::assertSame([['lat' => 40.7608, 'lon' => -111.891], ['lat' => 40.6461, 'lon' => -111.498]], $body['locations']);
    }

    public function testAvoidTollsSendsUseTollsZero(): void
    {
        $avoiding = $this->sentRouteBody($this->request($this->vehicle('car'), ['avoid_tolls' => 1]));
        self::assertSame(0.0, $avoiding['costing_options']['auto']['use_tolls']);

        $notAvoiding = $this->sentRouteBody($this->request($this->vehicle('car')));
        self::assertArrayNotHasKey('use_tolls', $notAvoiding['costing_options']['auto'], "Off means Valhalla's own default.");
    }

    public function testEveryVehicleTypeMapsToItsCosting(): void
    {
        $expected = [
            'car' => 'auto', 'suv' => 'auto', 'pickup' => 'auto',
            'rv' => 'truck', 'truck' => 'truck', 'truck_trailer' => 'truck',
            'motorcycle' => 'motorcycle', 'bicycle' => 'bicycle', 'walking' => 'pedestrian',
        ];

        foreach ($expected as $type => $costing) {
            $body = $this->sentRouteBody($this->request($this->vehicle($type)));
            self::assertSame($costing, $body['costing'], $type);
            self::assertArrayHasKey($costing, $body['costing_options'], $type);
        }
    }

    public function testTrailerAddsToLengthAndWeight(): void
    {
        $semi = $this->vehicle('truck_trailer', [
            'length_m' => '6.500', 'weight_kg' => '8200.00', 'has_trailer' => 1,
            'trailer_length_m' => '16.200', 'trailer_weight_kg' => '25000.00', 'axle_count' => 5,
        ]);
        $truck = $this->sentRouteBody($this->request($semi))['costing_options']['truck'];

        self::assertSame(22.7, $truck['length']);
        self::assertSame(33.2, $truck['weight']);
        self::assertSame(5, $truck['axle_count']);

        // A trailer left over on a type without one does not count.
        $boxTruck = $this->vehicle('truck', ['trailer_length_m' => '5.000', 'trailer_weight_kg' => '3000.00']);
        self::assertSame(10.7, $this->sentRouteBody($this->request($boxTruck))['costing_options']['truck']['length']);
    }

    public function testPreferencesAndEasyPersonalityMapToCostingOptions(): void
    {
        $avoidAll = $this->sentRouteBody($this->request($this->vehicle('rv'), ['avoid_highways' => 1, 'avoid_ferries' => 1]))['costing_options']['truck'];
        self::assertSame(0.0, $avoidAll['use_highways']);
        self::assertSame(0.0, $avoidAll['use_ferry']);

        $easy = $this->sentRouteBody($this->request($this->vehicle('car'), ['personality' => 'easy']))['costing_options']['auto'];
        self::assertSame(0.4, $easy['use_highways'], "A little under Valhalla's 0.5.");
        self::assertSame(15, $easy['maneuver_penalty'], "Up from Valhalla's 5 s.");

        // Avoiding highways outright wins over easy's slight dislike.
        $both = $this->sentRouteBody($this->request($this->vehicle('car'), ['personality' => 'easy', 'avoid_highways' => 1]))['costing_options']['auto'];
        self::assertSame(0.0, $both['use_highways']);

        $fastest = $this->sentRouteBody($this->request($this->vehicle('car')))['costing_options']['auto'];
        self::assertArrayNotHasKey('use_highways', $fastest);
        self::assertArrayNotHasKey('maneuver_penalty', $fastest);

        // Hills: only bicycle and pedestrian costings have use_hills.
        $bike = $this->sentRouteBody($this->request($this->vehicle('bicycle'), ['avoid_mountains' => 1, 'avoid_tolls' => 1]))['costing_options']['bicycle'];
        self::assertSame(['use_hills' => 0.0], $bike, 'No toll option on a bicycle.');
    }

    public function testBicycleWithNoOptionsStillSendsAnObject(): void
    {
        $this->sent = [];
        $this->provider($this->ok(['trip' => $this->trip(5, 900)]))->route($this->request(['id' => 1, 'type' => 'bicycle', 'length_m' => null]));

        $raw = json_encode($this->sent[0]['body']);
        self::assertSame([], $this->sent[0]['body']['costing_options']['bicycle']);
        self::assertStringContainsString('"costing":"bicycle"', $raw);
    }

    public function testParsesTheRouteAndItsAlternates(): void
    {
        $provider = $this->provider($this->ok([
            'trip' => $this->trip(53.265, 2157.2, ['has_toll' => true]),
            'alternates' => [
                ['trip' => $this->trip(54.1, 2772, ['has_highway' => false])],
                ['trip' => $this->trip(60.0, 3000, ['has_time_restrictions' => true]) + ['warnings' => [['code' => 1, 'text' => 'Something was clamped']]]],
            ],
        ]));

        $routes = $provider->route($this->request($this->vehicle('car')));

        self::assertCount(3, $routes);
        self::assertSame(53265.0, $routes[0]->distanceM);
        self::assertSame(2157.2, $routes[0]->durationS);
        self::assertTrue($routes[0]->hasToll);
        self::assertFalse($routes[1]->hasHighway);
        self::assertTrue($routes[2]->hasTimeRestrictions);
        self::assertSame(['Something was clamped'], $routes[2]->warnings);
        self::assertSame([], $routes[0]->violations);
        self::assertCount(3, Polyline::decode($routes[0]->polyline));
    }

    public function testImperialUsersGetMilesAndUsEnglishInstructions(): void
    {
        $body = $this->sentRouteBody($this->request($this->vehicle('car'), [], 'imperial'));

        self::assertSame('miles', $body['units']);
        self::assertSame('en-US', $body['language']);
        self::assertSame('instructions', $body['directions_type']);
    }

    public function testMetricUsersGetKilometresAndBritishEnglishInstructions(): void
    {
        $body = $this->sentRouteBody($this->request($this->vehicle('car'), [], 'metric'));

        self::assertSame('kilometers', $body['units']);
        self::assertSame('en-GB', $body['language']);
    }

    public function testDistancesInMilesComeBackInMetres(): void
    {
        $trip = $this->trip(33.3968, 2159.4);
        $trip['legs'][0]['maneuvers'] = [['type' => 1, 'instruction' => 'Drive north on Main Street.', 'length' => 0.1342, 'time' => 24.3, 'begin_shape_index' => 0, 'end_shape_index' => 2]];

        $routes = $this->provider($this->ok(['trip' => $trip]))->route($this->request($this->vehicle('car'), [], 'imperial'));

        self::assertSame(53746.9, $routes[0]->distanceM);
        self::assertSame(216.0, $routes[0]->maneuvers[0]->lengthM);
    }

    /** The maneuvers of the real SLC to Park City route, as Valhalla 3.9 words them, trimmed. */
    public function testManeuversAreMappedIntoProviderNeutralValues(): void
    {
        $trip = $this->trip(33.4, 2159);
        $trip['legs'][0]['maneuvers'] = [
            ['type' => 1, 'instruction' => 'Drive north on Main Street.', 'verbal_pre_transition_instruction' => 'Drive north on Main Street. Then Turn right onto 300 South.', 'verbal_post_transition_instruction' => 'Continue for 700 feet.', 'street_names' => ['Main Street'], 'length' => 0.1342, 'time' => 24.325, 'begin_shape_index' => 0, 'end_shape_index' => 1],
            ['type' => 20, 'instruction' => 'Take exit 145 on the right onto SR 224 South.', 'verbal_transition_alert_instruction' => 'Take exit 145 on the right.', 'verbal_pre_transition_instruction' => 'Take exit 145 on the right onto SR 224 South.', 'length' => 0.6431, 'time' => 41.9, 'begin_shape_index' => 1, 'end_shape_index' => 2],
            ['type' => 26, 'instruction' => 'Enter the roundabout and take the 2nd exit.', 'roundabout_exit_count' => 2, 'length' => 0.1, 'time' => 12, 'begin_shape_index' => 2, 'end_shape_index' => 2],
            ['type' => 33, 'instruction' => 'Transit connection.', 'length' => 0, 'time' => 0, 'begin_shape_index' => 2, 'end_shape_index' => 2],
            ['type' => 4, 'instruction' => 'You have arrived at your destination.', 'verbal_transition_alert_instruction' => 'You will arrive at your destination.', 'verbal_pre_transition_instruction' => 'You have arrived at your destination.', 'length' => 0.0, 'time' => 0.0, 'begin_shape_index' => 2, 'end_shape_index' => 2],
        ];

        $maneuvers = $this->provider($this->ok(['trip' => $trip]))->route($this->request($this->vehicle('car'), [], 'imperial'))[0]->maneuvers;

        self::assertSame(['start', 'exit_right', 'roundabout_enter', 'other', 'destination'], array_map(static fn ($maneuver) => $maneuver->type, $maneuvers));

        $start = $maneuvers[0];
        self::assertSame('Drive north on Main Street.', $start->instruction);
        self::assertNull($start->verbalAlert);
        self::assertSame('Drive north on Main Street. Then Turn right onto 300 South.', $start->verbalPre);
        self::assertSame('Continue for 700 feet.', $start->verbalPost);
        self::assertSame(['Main Street'], $start->streetNames);
        self::assertSame(24.325, $start->timeS);
        self::assertSame([0, 1], [$start->beginShapeIndex, $start->endShapeIndex]);

        self::assertSame('Take exit 145 on the right.', $maneuvers[1]->verbalAlert);
        self::assertSame([], $maneuvers[1]->streetNames);
        self::assertNull($maneuvers[1]->verbalPost);
        self::assertSame(2, $maneuvers[2]->roundaboutExitCount);
        self::assertNull($maneuvers[0]->roundaboutExitCount);
    }

    public function testManeuversOfLaterLegsPointIntoTheJoinedLine(): void
    {
        $trip = $this->trip(10, 600);
        $trip['legs'] = [
            ['shape' => Polyline::encode([[40.0, -111.0], [40.05, -111.05], [40.1, -111.1]]), 'maneuvers' => [
                ['type' => 1, 'instruction' => 'Drive north.', 'length' => 1, 'time' => 60, 'begin_shape_index' => 0, 'end_shape_index' => 2],
                ['type' => 4, 'instruction' => 'You have arrived at your stop.', 'length' => 0, 'time' => 0, 'begin_shape_index' => 2, 'end_shape_index' => 2],
            ]],
            ['shape' => Polyline::encode([[40.1, -111.1], [40.2, -111.2]]), 'maneuvers' => [
                ['type' => 1, 'instruction' => 'Drive north again.', 'length' => 1, 'time' => 60, 'begin_shape_index' => 0, 'end_shape_index' => 0],
                ['type' => 10, 'instruction' => 'Turn right.', 'length' => 1, 'time' => 60, 'begin_shape_index' => 0, 'end_shape_index' => 1],
                ['type' => 4, 'instruction' => 'You have arrived at your destination.', 'length' => 0, 'time' => 0, 'begin_shape_index' => 1, 'end_shape_index' => 1],
            ]],
        ];

        $route = $this->provider($this->ok(['trip' => $trip]))->route($this->request($this->vehicle('car')))[0];

        // The stop between legs is neither an arrival nor a fresh start.
        self::assertSame(['start', 'right', 'destination'], array_map(static fn ($maneuver) => $maneuver->type, $route->maneuvers));
        self::assertSame([2, 3], [$route->maneuvers[1]->beginShapeIndex, $route->maneuvers[1]->endShapeIndex]);
        self::assertSame(3, $route->maneuvers[2]->beginShapeIndex);
        self::assertCount(4, Polyline::decode($route->polyline));
    }

    public function testRerouteSendsTheHeadingWithATolerance(): void
    {
        $request = $this->request($this->vehicle('car'))->rerouteFrom(40.70, -111.70, 452.4);
        $body = $this->sentRouteBody($request);

        self::assertSame(['lat' => 40.70, 'lon' => -111.70, 'heading' => 92, 'heading_tolerance' => ValhallaProvider::HEADING_TOLERANCE], $body['locations'][0]);
        self::assertSame(0, $body['alternates']);
        self::assertArrayNotHasKey('heading', $this->sentRouteBody($this->request($this->vehicle('car')))['locations'][0]);
    }

    public function testMultipleLegsAreJoinedIntoOnePolyline(): void
    {
        $trip = $this->trip(10, 600);
        $trip['legs'] = [
            ['shape' => Polyline::encode([[40.0, -111.0], [40.1, -111.1]])],
            ['shape' => Polyline::encode([[40.1, -111.1], [40.2, -111.2]])],
        ];

        $routes = $this->provider($this->ok(['trip' => $trip]))->route($this->request($this->vehicle('car')));

        self::assertSame([[40.0, -111.0], [40.1, -111.1], [40.2, -111.2]], Polyline::decode($routes[0]->polyline));
    }

    public function testElevationAsksForASampledRangeProfile(): void
    {
        $this->sent = [];
        $provider = $this->provider($this->ok(['range_height' => [[0, 1300], [50, 1301.5], [100, null]]]));

        $profile = $provider->elevation('abc', 75.0);

        self::assertSame('http://valhalla.test:8002/height', $this->sent[0]['url']);
        self::assertSame(['encoded_polyline' => 'abc', 'shape_format' => 'polyline6', 'range' => true, 'resample_distance' => 75.0, 'height_precision' => 1], $this->sent[0]['body']);
        self::assertSame([[0.0, 1300.0], [50.0, 1301.5], [100.0, null]], $profile->samples);
    }

    public function testNoPathIsANoRouteError(): void
    {
        $provider = $this->provider(['status' => 400, 'body' => json_encode(['error_code' => 442, 'error' => 'No path could be found for input', 'status_code' => 400]), 'error' => '']);

        try {
            $provider->route($this->request($this->vehicle('rv')));
            self::fail('Expected a RoutingException.');
        } catch (RoutingException $exception) {
            self::assertSame(RoutingException::NO_ROUTE, $exception->reason);
            self::assertSame(422, $exception->httpStatus());
        }
    }

    public function testUnreachableServerIsUnavailableNotAFakeRoute(): void
    {
        $cases = [
            'connection refused' => ['status' => 0, 'body' => null, 'error' => 'Failed to connect to valhalla.test port 8002'],
            'server error' => ['status' => 500, 'body' => '{"error_code": 199, "error": "Unknown"}', 'error' => ''],
            'not json' => ['status' => 200, 'body' => '<html>proxy error</html>', 'error' => ''],
            'no legs' => $this->ok(['trip' => ['summary' => ['length' => 1, 'time' => 1], 'legs' => []]]),
            'bad shape' => $this->ok(['trip' => ['summary' => ['length' => 1, 'time' => 1], 'legs' => [['shape' => '_']]]]),
        ];

        foreach ($cases as $case => $response) {
            try {
                $this->provider($response)->route($this->request($this->vehicle('car')));
                self::fail("Expected a RoutingException for {$case}.");
            } catch (RoutingException $exception) {
                self::assertSame(RoutingException::UNAVAILABLE, $exception->reason, $case);
                self::assertSame(503, $exception->httpStatus(), $case);
            }
        }
    }

    public function testFromEnvNeedsAUrl(): void
    {
        $previous = $_ENV['VALHALLA_URL'] ?? null;
        $_ENV['VALHALLA_URL'] = '';

        try {
            ValhallaProvider::fromEnv();
            self::fail('Expected a RoutingException.');
        } catch (RoutingException $exception) {
            self::assertSame(RoutingException::NOT_CONFIGURED, $exception->reason);
        } finally {
            if ($previous === null) {
                unset($_ENV['VALHALLA_URL']);
            } else {
                $_ENV['VALHALLA_URL'] = $previous;
            }
        }
    }

    /** trace_attributes' answer for $points: the same shape back, and these edges. */
    private function traced(array $points, array $edges): array
    {
        return $this->ok(['shape' => Polyline::encode($points), 'edges' => $edges]);
    }

    public function testSpeedLimitsWalkTheRoutesEdgesAndJoinEqualStretches(): void
    {
        $this->sent = [];
        $points = [[40.0, -111.0], [40.001, -111.0], [40.002, -111.0], [40.003, -111.0], [40.004, -111.0], [40.005, -111.0]];
        $provider = $this->provider($this->traced($points, [
            ['speed_limit' => 56, 'begin_shape_index' => 0, 'end_shape_index' => 1],
            ['speed_limit' => 56, 'begin_shape_index' => 1, 'end_shape_index' => 2],
            ['begin_shape_index' => 2, 'end_shape_index' => 3],
            ['speed_limit' => 89, 'begin_shape_index' => 3, 'end_shape_index' => 4],
            ['speed_limit' => 'unlimited', 'begin_shape_index' => 4, 'end_shape_index' => 5],
        ]));

        self::assertSame([[0, 2, 56], [3, 4, 89]], $provider->speedLimits(Polyline::encode($points), 'rv'), 'Unknown and unlimited stretches have no limit.');

        self::assertCount(1, $this->sent);
        self::assertSame('http://valhalla.test:8002/trace_attributes', $this->sent[0]['url']);
        $body = $this->sent[0]['body'];
        self::assertSame('edge_walk', $body['shape_match']);
        self::assertSame('truck', $body['costing'], 'An RV is walked with the costing it was routed with.');
        self::assertSame('kilometers', $body['units']);
        self::assertSame($points, Polyline::decode($body['encoded_polyline']));
        self::assertSame(['edge.speed_limit', 'edge.begin_shape_index', 'edge.end_shape_index', 'shape'], $body['filters']['attributes']);
    }

    public function testALongRouteIsSentInPiecesWhoseIndexesJoinUp(): void
    {
        $this->sent = [];
        // About 426 km between each pair of points: one piece each.
        $points = [[40.0, -111.0], [40.0, -106.0], [40.0, -101.0]];
        $provider = $this->provider(
            $this->traced([$points[0], $points[1]], [['speed_limit' => 105, 'begin_shape_index' => 0, 'end_shape_index' => 1]]),
            $this->traced([$points[1], $points[2]], [['speed_limit' => 105, 'begin_shape_index' => 0, 'end_shape_index' => 1]]),
        );

        self::assertSame([[0, 2, 105]], $provider->speedLimits(Polyline::encode($points), 'car'));
        self::assertCount(2, $this->sent);
        self::assertSame([$points[0], $points[1]], Polyline::decode($this->sent[0]['body']['encoded_polyline']));
        self::assertSame([$points[1], $points[2]], Polyline::decode($this->sent[1]['body']['encoded_polyline']), 'The next piece starts where the last ended.');
    }

    public function testAPieceValhallaRefusesGoesWithoutLimitsAndTheRestKeepsThem(): void
    {
        $points = [[40.0, -111.0], [40.0, -106.0], [40.0, -101.0], [40.0, -96.0]];
        $provider = $this->provider(
            ['status' => 400, 'body' => json_encode(['error_code' => 443, 'error' => 'Exact route match algorithm failed to find path']), 'error' => ''],
            // Valhalla's copy of the piece doesn't match it point for point: its indexes can't be trusted.
            $this->traced([$points[1]], [['speed_limit' => 89, 'begin_shape_index' => 0, 'end_shape_index' => 1]]),
            $this->traced([$points[2], $points[3]], [['speed_limit' => 97, 'begin_shape_index' => 0, 'end_shape_index' => 1]]),
        );

        self::assertSame([[2, 3, 97]], $provider->speedLimits(Polyline::encode($points), 'car'));
    }

    public function testAPointValhallaRepeatsInItsCopyStillLinesUp(): void
    {
        // It doubles a piece's last point when the piece ends exactly on a road's end.
        $points = [[40.0, -111.0], [40.001, -111.0], [40.002, -111.0]];
        $provider = $this->provider($this->ok([
            'shape' => Polyline::encode([...$points, $points[2]]),
            'edges' => [
                ['speed_limit' => 56, 'begin_shape_index' => 0, 'end_shape_index' => 1],
                ['speed_limit' => 89, 'begin_shape_index' => 1, 'end_shape_index' => 3],
            ],
        ]));

        self::assertSame([[0, 1, 56], [1, 2, 89]], $provider->speedLimits(Polyline::encode($points), 'car'));
    }

    public function testSpeedLimitsFromAnEngineThatIsDownAreUnavailable(): void
    {
        $points = Polyline::encode([[40.0, -111.0], [40.001, -111.0]]);

        foreach ([
            'connection refused' => ['status' => 0, 'body' => null, 'error' => 'Failed to connect to valhalla.test port 8002'],
            'server error' => ['status' => 500, 'body' => '{"error_code": 199, "error": "Unknown"}', 'error' => ''],
        ] as $case => $response) {
            try {
                $this->provider($response)->speedLimits($points, 'car');
                self::fail("Expected a RoutingException for {$case}.");
            } catch (RoutingException $exception) {
                self::assertSame(RoutingException::UNAVAILABLE, $exception->reason, $case);
            }
        }
    }

    public function testOnlyMotorVehiclesGetSpeedLimits(): void
    {
        $this->sent = [];
        $points = Polyline::encode([[40.0, -111.0], [40.001, -111.0]]);

        self::assertSame([], $this->provider()->speedLimits($points, 'bicycle'));
        self::assertSame([], $this->provider()->speedLimits($points, 'walking'));
        self::assertSame([], $this->sent, 'Nothing is asked.');
    }

    public function testVehicleLimitsNameOnlyWhatTheCostingApplies(): void
    {
        $provider = $this->provider();

        self::assertSame(
            ['height_m' => 3.8, 'width_m' => 2.6, 'length_m' => 10.7, 'weight_kg' => 10000.0, 'axle_load_kg' => 6500.0],
            $provider->vehicleLimits($this->request($this->vehicle('rv')))
        );
        self::assertSame(['height_m' => 3.8, 'width_m' => 2.6], $provider->vehicleLimits($this->request($this->vehicle('pickup'))));
        self::assertSame([], $provider->vehicleLimits($this->request($this->vehicle('motorcycle'))));
    }
}
