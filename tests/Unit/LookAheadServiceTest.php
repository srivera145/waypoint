<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Traffic\TrafficIncident;
use Keel\App\Services\Weather\WeatherEvent;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;
use Tests\Support\RestAreaFakes;

class LookAheadServiceTest extends TestCase
{
    private const MILE = RouteLine::METRES_PER_MILE;

    public static function context(array $overrides = []): array
    {
        return $overrides + [
            'vehicle_type' => 'car',
            'unit_system' => 'imperial',
            'user_id' => 1,
            'destination' => 'Richfield',
            'mode' => LookAheadService::PLANNING,
            'deadline' => microtime(true) + 5,
        ];
    }

    /** These roads have no fuel to speak of; where that is not the point, leave the gaps out. */
    private static function withoutGaps(array $items): array
    {
        return array_values(array_filter($items, static fn (array $item): bool => $item['kind'] !== 'fuel_gap'));
    }

    private static function now(): \Closure
    {
        return static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-20T18:00:00Z');
    }

    private static function incident(string $id, string $category, float $mile, float $metresOff, ?int $delay = null, ?string $road = 'I-15', array $crossStreets = []): TrafficIncident
    {
        $lat = 40.0 + $metresOff / (RouteLine::EARTH_RADIUS_M * M_PI / 180);

        return new TrafficIncident($id, $category, '', [[$lat, CorridorServiceTest::lngAt($mile)]], $delay, $road, 'TomTom', $crossStreets);
    }

    private static function traffic(array $items): array
    {
        return array_values(array_filter($items, static fn (array $item): bool => in_array($item['kind'], TrafficIncident::CATEGORIES, true)));
    }

    private static function rain(float $mile): WeatherEvent
    {
        return new WeatherEvent('rain:' . $mile, 'precipitation', 'Heavy rain', '80% chance around 1 PM.', 'warning', 40.0, CorridorServiceTest::lngAt($mile), $mile * self::MILE, 'Heavy rain expected');
    }

    public function testEverythingComesInOneListOrderedByDistanceWithTheDestinationLast(): void
    {
        $places = (new FakePlaceSource())
            ->add('fuel', 40.0, CorridorServiceTest::lngAt(30), [], 'Fuel at 30')
            ->add('food', 40.0, CorridorServiceTest::lngAt(8), [], 'Diner at 8');
        $service = new LookAheadService(
            new CorridorService($places),
            new FakeWeatherProvider([self::rain(41)]),
            new FakeTrafficProvider([self::incident('a', TrafficIncident::ACCIDENT, 20, 10)]),
            self::now(),
        );

        $result = $service->build(CorridorServiceTest::road(150), 0.0, self::context());
        $titles = array_column(self::withoutGaps($result['items']), 'title');

        self::assertSame(['Diner at 8', 'Accident · I-15', 'Fuel at 30', 'Heavy rain', 'Richfield'], $titles);
        self::assertSame('destination', end($result['items'])['kind']);
        self::assertEqualsWithDelta(150 * self::MILE, end($result['items'])['distance_ahead_m'], 5.0);

        foreach ($result['items'] as $item) {
            self::assertSame(['id', 'kind', 'icon', 'title', 'detail', 'distance_ahead_m', 'along_m', 'eta', 'lat', 'lng', 'severity', 'source', 'spoken'], array_slice(array_keys($item), 0, 13));
            self::assertContains($item['severity'], ['info', 'notice', 'warning']);
        }

        self::assertSame([], $result['notes']);
    }

    public function testTheEtaIsWhenTheVehicleGetsThere(): void
    {
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider([self::rain(30)]), new FakeTrafficProvider(), self::now());

        // The road is driven at 60 mph, and the list asked for from mile 10.
        $result = $service->build(CorridorServiceTest::road(120), 10 * self::MILE, self::context());
        $rain = array_values(array_filter($result['items'], static fn (array $item): bool => $item['kind'] === 'weather'))[0];

        self::assertEqualsWithDelta(20 * self::MILE, $rain['distance_ahead_m'], 5.0);
        self::assertSame('2026-11-20T18:20:00+00:00', $rain['eta']);
    }

    public function testWeatherIsSampledAboutEveryTenMilesAndLessOnShortRoutes(): void
    {
        $weather = new FakeWeatherProvider();
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), $weather, new FakeTrafficProvider(), self::now());

        $service->build(CorridorServiceTest::road(150), 0.0, self::context());
        $service->build(CorridorServiceTest::road(25), 0.0, self::context());
        $service->build(CorridorServiceTest::road(3), 0.0, self::context());

        self::assertCount(11, $weather->calls[0]);
        self::assertEqualsWithDelta(100 * self::MILE, end($weather->calls[0])->alongM, 1.0);
        self::assertSame('2026-11-20T18:10:00+00:00', $weather->calls[0][1]->eta->format(DATE_ATOM));
        self::assertCount(4, $weather->calls[1]);
        self::assertCount(2, $weather->calls[2]);
    }

    public function testIncidentsCountWithinOneHundredMetresOfTheRouteOnly(): void
    {
        $traffic = new FakeTrafficProvider([
            self::incident('near', TrafficIncident::CLOSURE, 12, 60),
            self::incident('far', TrafficIncident::CLOSURE, 14, 400),
            self::incident('works', TrafficIncident::CONSTRUCTION, 16, -90, 720),
        ]);
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), $traffic, self::now());

        $items = $service->build(CorridorServiceTest::road(50), 0.0, self::context())['items'];
        $incidents = array_values(array_filter($items, static fn (array $item): bool => $item['source'] === 'TomTom'));

        self::assertSame(['near', 'works'], array_column($incidents, 'id'));
        self::assertSame('warning', $incidents[0]['severity']);
        self::assertSame('Road closure reported', $incidents[0]['spoken']);
        self::assertStringNotContainsString('Delay', $incidents[0]['detail']);
        self::assertSame('notice', $incidents[1]['severity']);
        self::assertStringContainsString('Delay about 12 min', $incidents[1]['detail']);
    }

    public function testTrafficIsLeftOutOfADriveWhenTheProviderIsNotLicensedForNavigation(): void
    {
        $traffic = new FakeTrafficProvider([self::incident('x', TrafficIncident::CLOSURE, 5, 0)], navigation: false);
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), $traffic, self::now());

        $planning = $service->build(CorridorServiceTest::road(20), 0.0, self::context());
        $driving = $service->build(CorridorServiceTest::road(20), 0.0, self::context(['mode' => LookAheadService::NAVIGATION]));

        self::assertSame(1, $planning['traffic']['count']);
        self::assertFalse($driving['traffic']['enabled']);
        self::assertSame(1, $traffic->calls);
        self::assertSame([], $driving['notes']);
    }

    public function testAWeatherOutageCostsOnlyTheWeather(): void
    {
        $places = (new FakePlaceSource())->add('fuel', 40.0, CorridorServiceTest::lngAt(5), [], 'Fuel');
        $service = new LookAheadService(new CorridorService($places), FakeWeatherProvider::down(), new FakeTrafficProvider(), self::now());

        $result = $service->build(CorridorServiceTest::road(20), 0.0, self::context());

        self::assertFalse($result['weather']['available']);
        self::assertSame(['Some info unavailable'], $result['notes']);
        self::assertSame(['Fuel', 'Richfield'], array_column($result['items'], 'title'));
    }

    public function testLargeVehiclesHearLikelyOrUnverifiedAndNothingStronger(): void
    {
        $places = (new FakePlaceSource())
            ->add('truck_stop', 40.0, CorridorServiceTest::lngAt(5), ['amenity' => 'fuel', 'hgv' => 'yes'], 'Big Rig Stop')
            ->add('fuel', 40.0, CorridorServiceTest::lngAt(12), ['hgv' => 'yes'], 'Fuel HGV')
            ->add('fuel', 40.0, CorridorServiceTest::lngAt(18), [], 'Corner Gas')
            ->add('campground', 40.0, CorridorServiceTest::lngAt(24), ['motorhome' => 'yes'], 'RV Park')
            ->add('campground', 40.0, CorridorServiceTest::lngAt(30), [], 'Tent Camp');
        $service = new LookAheadService(new CorridorService($places), new FakeWeatherProvider(), new FakeTrafficProvider(), self::now());

        $rv = array_column($service->build(CorridorServiceTest::road(40), 0.0, self::context(['vehicle_type' => 'rv']))['items'], 'detail', 'title');
        $car = array_column($service->build(CorridorServiceTest::road(40), 0.0, self::context())['items'], 'detail', 'title');

        self::assertStringContainsString('Large-vehicle access likely', $rv['Big Rig Stop']);
        self::assertStringContainsString('Large-vehicle access likely', $rv['Fuel HGV']);
        self::assertStringContainsString('Large-vehicle access unverified', $rv['Corner Gas']);
        self::assertStringContainsString('RV sites likely', $rv['RV Park']);
        self::assertStringContainsString('RV access unverified', $rv['Tent Camp']);

        foreach ([...array_values($rv), ...array_values($car)] as $detail) {
            self::assertDoesNotMatchRegularExpression('/\bfits\b|\bsuitable\b|\bclears\b|\bguaranteed\b/i', $detail);
        }

        self::assertStringNotContainsString('Large-vehicle', implode(' ', $car));
    }

    public function testTheWindowIsOneHundredMilesFromTheProgressGiven(): void
    {
        $places = new FakePlaceSource();

        foreach ([3, 50, 104, 160] as $mile) {
            $places->add('rest_area', 40.0, CorridorServiceTest::lngAt($mile), [], "Rest {$mile}");
        }

        $service = new LookAheadService(new CorridorService($places), new FakeWeatherProvider(), new FakeTrafficProvider(), self::now(), restAreas: RestAreaFakes::servingAll($places));
        $result = $service->build(CorridorServiceTest::road(200), 5 * self::MILE, self::context());

        $items = self::withoutGaps($result['items']);

        // Rest areas within the window, and the first one past it (so the next is always known).
        self::assertSame(['Eastbound rest area', 'Eastbound rest area', 'Eastbound rest area', 'Richfield'], array_column($items, 'title'));
        self::assertSame(['Rest 50', 'Rest 104', 'Rest 160'], array_map(static fn (array $item): string => explode(' · ', $item['detail'])[0], array_slice($items, 0, 3)));
        self::assertEqualsWithDelta(45 * self::MILE, $items[0]['distance_ahead_m'], 5.0);
    }

    public function testMetricUsersGetKilometres(): void
    {
        $places = (new FakePlaceSource())->add('fuel', 40.0, CorridorServiceTest::lngAt(2))->add('fuel', 40.0, CorridorServiceTest::lngAt(90));
        $service = new LookAheadService(new CorridorService($places), new FakeWeatherProvider(), new FakeTrafficProvider(), self::now());

        $gap = array_values(array_filter($service->build(CorridorServiceTest::road(100), 0.0, self::context(['unit_system' => 'metric']))['items'], static fn (array $item): bool => $item['kind'] === 'fuel_gap'))[0];

        self::assertSame('Last fuel for 142 km', $gap['title']);
        self::assertSame('Last fuel for 142 kilometres', $gap['spoken']);
    }

    public function testAPlanSaysAnOptionAvoidsAClosureOnlyWhenTheFastestRouteHasOne(): void
    {
        $road = static fn (float $lat): string => \Keel\App\Services\Routing\Polyline::encode([[$lat, -112.0], [$lat, CorridorServiceTest::lngAt(60)]]);
        $option = static fn (string $label, float $lat): array => [
            'label' => $label,
            'polyline' => $road($lat),
            'summary' => ['distance_m' => 60 * self::MILE, 'duration_s' => 3600],
            'maneuvers' => [],
            'explanation' => 'A different way there, for comparison.',
            'reasons' => [['code' => 'alternate', 'text' => 'A different way there, for comparison.']],
        ];
        $plan = ['unit_system' => 'imperial', 'vehicle' => ['type' => 'car'], 'options' => [$option('fastest', 40.0), $option('alternate', 40.2)]];
        $closure = self::incident('c', TrafficIncident::CLOSURE, 23, 0);
        $service = static fn (array $incidents): LookAheadService => new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), new FakeTrafficProvider($incidents), self::now());

        $planned = $service([$closure])->forPlan($plan, 1, 'Moab');

        self::assertSame('A different way there, for comparison. Avoids a road closure reported 23 mi ahead on the fastest route.', $planned['options'][1]['explanation']);
        self::assertSame('avoids_closure', end($planned['options'][1]['reasons'])['code']);
        self::assertStringNotContainsString('closure', $planned['options'][0]['explanation']);
        self::assertSame('Moab', end($planned['options'][0]['look_ahead']['items'])['title']);

        // No closure, or no traffic data: nothing said.
        self::assertSame('A different way there, for comparison.', $service([])->forPlan($plan, 1, 'Moab')['options'][1]['explanation']);
        $noTraffic = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), (new \ReflectionClass(\Keel\App\Services\LookAhead\LookAheadProviders::class))->getMethod('noTraffic')->invoke(null), self::now());
        self::assertSame('A different way there, for comparison.', $noTraffic->forPlan($plan, 1, 'Moab')['options'][1]['explanation']);
    }

    public function testIncidentsOfOneTypeOnOneRoadCloseTogetherAreOneItem(): void
    {
        $traffic = new FakeTrafficProvider([
            // One closure listed twice, 160 m apart, with different delays.
            self::incident('c-north', TrafficIncident::CLOSURE, 20.1, 0, 900, 'I-15', ['Exit 188', 'Exit 190']),
            self::incident('c-south', TrafficIncident::CLOSURE, 20.0, 0, 300, 'I-15', ['Exit 190', 'Exit 188']),
            // Same road, 5 miles on: another closure.
            self::incident('c-later', TrafficIncident::CLOSURE, 25.0, 0),
            // Same place, another type, or another road: never merged into it.
            self::incident('crash', TrafficIncident::ACCIDENT, 20.05, 0),
            self::incident('us89', TrafficIncident::CLOSURE, 20.05, 0, null, 'US-89'),
            // No road named: never merged, even right beside another closure.
            self::incident('bare-1', TrafficIncident::CLOSURE, 30.0, 0, null, null),
            self::incident('bare-2', TrafficIncident::CLOSURE, 30.01, 0, null, null),
        ]);
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), $traffic, self::now());

        $items = self::traffic($service->build(CorridorServiceTest::road(60), 0.0, self::context())['items']);
        $byTitle = array_map(static fn (array $item): string => $item['title'] . ' @' . round($item['along_m'] / self::MILE, 2), $items);

        self::assertSame(['Road closed · I-15 @20', 'Accident · I-15 @20.05', 'Road closed · US-89 @20.05', 'Road closed · I-15 @25', 'Road closed @30', 'Road closed @30.01'], $byTitle);
        self::assertSame('c-south', $items[0]['id'], 'The earliest listing names the item');
        self::assertSame(900, $items[0]['delay_s'], 'The largest delay of those merged');
        self::assertSame('Between Exit 190 and Exit 188 · Delay about 15 min', $items[0]['detail']);
        self::assertSame(2, $items[0]['incident_count']);
    }

    public function testADriveRefreshCanLeaveTrafficOut(): void
    {
        $traffic = new FakeTrafficProvider([self::incident('x', TrafficIncident::CLOSURE, 5, 0)]);
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider([self::rain(30)]), $traffic, self::now());

        $result = $service->build(CorridorServiceTest::road(60), 0.0, self::context(['mode' => LookAheadService::NAVIGATION, 'traffic' => false]));

        self::assertSame(0, $traffic->calls);
        self::assertSame([], $traffic->prefetched);
        self::assertTrue($result['traffic']['enabled']);
        self::assertFalse($result['traffic']['refreshed']);
        self::assertSame([], self::traffic($result['items']));
        self::assertContains('Heavy rain', array_column($result['items'], 'title'), 'Weather still comes');
        self::assertSame([], $result['notes']);

        $full = $service->build(CorridorServiceTest::road(60), 0.0, self::context(['mode' => LookAheadService::NAVIGATION]));
        self::assertTrue($full['traffic']['refreshed']);
        self::assertCount(1, self::traffic($full['items']));
    }

    public function testTrafficStartsBeforeTheWeatherAndHasItsOwnDeadline(): void
    {
        $traffic = new FakeTrafficProvider([self::incident('x', TrafficIncident::CLOSURE, 5, 0)]);
        $weather = new class ($traffic) extends FakeWeatherProvider {
            public array $seen = [];

            public function __construct(private FakeTrafficProvider $traffic)
            {
                parent::__construct([], true);
            }

            public function forecast(array $samples, string $vehicleType, string $unitSystem, float $deadline): \Keel\App\Services\Weather\WeatherReport
            {
                $this->seen = ['deadline' => $deadline, 'traffic_started' => count($this->traffic->prefetched)];

                return parent::forecast($samples, $vehicleType, $unitSystem, $deadline);
            }
        };
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), $weather, $traffic, self::now());
        $now = microtime(true);

        $result = $service->build(CorridorServiceTest::road(60), 0.0, self::context(['weather_deadline' => $now + 6, 'traffic_deadline' => $now + 4]));

        self::assertSame(1, $weather->seen['traffic_started'], 'Traffic was already on its way when the weather began');
        self::assertSame($now + 6, $weather->seen['deadline']);
        self::assertSame([$now + 4], $traffic->deadlines);
        self::assertSame($now + 4, $traffic->prefetched[0]['deadline']);
        // The weather is down; the traffic is not.
        self::assertFalse($result['weather']['available']);
        self::assertTrue($result['traffic']['available']);
        self::assertCount(1, self::traffic($result['items']));
        self::assertSame(['Some info unavailable'], $result['notes']);
    }

    public function testEachSourcesBudgetComesFromConfig(): void
    {
        $_ENV['WEATHER_TIMEOUT_MS'] = '2500';
        $_ENV['TRAFFIC_TIMEOUT_MS'] = '1200';

        try {
            $before = microtime(true);
            $deadlines = LookAheadService::deadlines();
            self::assertEqualsWithDelta($before + 2.5, $deadlines['weather_deadline'], 0.05);
            self::assertEqualsWithDelta($before + 1.2, $deadlines['traffic_deadline'], 0.05);
        } finally {
            unset($_ENV['WEATHER_TIMEOUT_MS'], $_ENV['TRAFFIC_TIMEOUT_MS']);
        }

        $before = microtime(true);
        $deadlines = LookAheadService::deadlines();
        self::assertEqualsWithDelta($before + 6.0, $deadlines['weather_deadline'], 0.05);
        self::assertEqualsWithDelta($before + 4.0, $deadlines['traffic_deadline'], 0.05);
    }

    public function testTheSimulatorsFuelGapHidesFuelAndAddsALastStop(): void
    {
        $road = CorridorServiceTest::road(150);
        $places = new FakePlaceSource();

        foreach ([10, 20, 30, 40, 50, 60, 70, 80, 90, 100, 110] as $mile) {
            $places->add('fuel', 40.0, CorridorServiceTest::lngAt($mile), [], "Mile {$mile}");
        }

        $injections = \Keel\App\Services\LookAhead\Simulation\LookAheadSimulation::inject([], 'fuel_gap', $road, 5 * self::MILE);
        $source = new \Keel\App\Services\LookAhead\Simulation\SimulatedPlaceSource($places, $injections);
        $items = (new LookAheadService(new CorridorService($source), new FakeWeatherProvider(), new FakeTrafficProvider(), self::now()))
            ->build($road, 5 * self::MILE, self::context())['items'];
        $gap = array_values(array_filter($items, static fn (array $item): bool => $item['kind'] === 'fuel_gap'));

        // The pretend stop is 4 mi ahead (mile 9); real fuel resumes at mile 80.
        self::assertCount(1, $gap);
        self::assertSame('Last fuel for 71 mi', $gap[0]['title']);
        self::assertEqualsWithDelta(4 * self::MILE, $gap[0]['distance_ahead_m'], 30);
        self::assertStringStartsWith('Simulated fuel stop is the last stop.', $gap[0]['detail']);
    }
}

