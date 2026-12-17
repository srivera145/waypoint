<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\Http\HttpClient;
use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\Traffic\TomTomProvider;
use Keel\App\Services\Traffic\TrafficIncident;
use Keel\App\Services\Traffic\TrafficReport;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeWeatherProvider;
use Tests\TestCase;

/** TomTom's Incident Details v5, against canned answers in the documented shape. */
class TomTomProviderTest extends TestCase
{
    private array $requested = [];
    private array $headers = ['cache-control' => 'max-age=60'];

    /** What the fake TomTom answers with; null for incidents(). */
    private ?array $answer = null;

    private function provider(string $key = 'test-key', bool $navigation = false): TomTomProvider
    {
        return new TomTomProvider($key, 'https://api.tomtom.com', 1, 2, 120, $navigation, new HttpClient(function (array $requests): array {
            return array_map(function (array $request): array {
                $this->requested[] = $request['url'];

                return ['status' => 200, 'body' => json_encode(['incidents' => $this->answer ?? $this->incidents()]), 'error' => '', 'headers' => $this->headers];
            }, $requests);
        }));
    }

    /** The bbox of each request made, in order. */
    private function requestedTiles(): array
    {
        return array_map(static function (string $url): string {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return (string) $query['bbox'];
        }, $this->requested);
    }

    /** Three ways from downtown Salt Lake City to the airport, shaped like the live plan's. */
    private static function airportPlan(): array
    {
        $option = static fn (string $label, array $points): array => [
            'label' => $label,
            'polyline' => \Keel\App\Services\Routing\Polyline::encode($points),
            'summary' => ['distance_m' => 14000, 'duration_s' => 1000],
            'maneuvers' => [],
            'explanation' => 'A way there.',
            'reasons' => [['code' => 'alternate', 'text' => 'A way there.']],
        ];

        return ['unit_system' => 'imperial', 'vehicle' => ['type' => 'rv'], 'options' => [
            $option('fastest', [[40.7608, -111.8910], [40.7712, -111.9100], [40.7745, -111.9500], [40.7745, -111.9800], [40.7899, -111.9791]]),
            $option('alternate', [[40.7608, -111.8910], [40.7710, -111.8990], [40.7712, -111.9400], [40.7760, -111.9700], [40.7899, -111.9791]]),
            $option('alternate', [[40.7608, -111.8910], [40.7250, -111.9050], [40.7000, -111.9500], [40.7300, -111.9800], [40.7899, -111.9791]]),
        ]];
    }

    private static function lookAhead(TomTomProvider $provider): LookAheadService
    {
        return new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), $provider);
    }

    /**
     * Runs $work with PHP's error log in a file: what it returned, and what was logged.
     *
     * @return array{0: mixed, 1: string}
     */
    private static function logged(callable $work): array
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $file);

        try {
            $result = $work();
        } finally {
            ini_set('error_log', (string) $before);
        }

        $log = (string) file_get_contents($file);
        @unlink($file);

        return [$result, $log];
    }

    /** On the test road (latitude 40): a closure on it at mile 10, an accident 2 km off it, road works with a delay. */
    private function incidents(): array
    {
        $lng = static fn (float $mile): float => CorridorServiceTest::lngAt($mile);

        return [
            ['type' => 'Feature', 'geometry' => ['type' => 'LineString', 'coordinates' => [[$lng(10), 40.0003], [$lng(10.5), 40.0003]]],
                'properties' => ['id' => 'c1', 'iconCategory' => 8, 'magnitudeOfDelay' => 4, 'delay' => 0, 'from' => 'Exit 10', 'roadNumbers' => ['I-70'], 'events' => [['description' => 'Closed', 'code' => 401, 'iconCategory' => 8]]]],
            ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [$lng(15), 40.018]],
                'properties' => ['id' => 'a1', 'iconCategory' => 1, 'delay' => null, 'roadNumbers' => [], 'events' => [['description' => 'Accident', 'iconCategory' => 1]]]],
            ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [$lng(20), 39.9995]],
                'properties' => ['id' => 'w1', 'iconCategory' => 9, 'delay' => 420, 'roadNumbers' => ['I-70'], 'events' => [['description' => 'Roadworks', 'iconCategory' => 9]]]],
            // A jam: not a category Waypoint asks for, so ignored even if sent.
            ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [$lng(25), 40.0]],
                'properties' => ['id' => 'j1', 'iconCategory' => 6, 'events' => []]],
        ];
    }

    public function testWithoutAKeyTrafficIsOffAndNothingIsAsked(): void
    {
        $provider = $this->provider('');
        $report = $provider->incidents([[-112, 40, -111.9, 40.1]], 1, 'en-US', microtime(true) + 5);

        self::assertFalse($provider->enabled());
        self::assertFalse($report->enabled);
        self::assertTrue($report->available);
        self::assertSame([], $this->requested);
    }

    public function testIncidentsNearTheRouteAppearAndFarOnesAreFilteredOut(): void
    {
        $user = $this->createUser();
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), $this->provider());

        $result = $service->build(CorridorServiceTest::road(40), 0.0, LookAheadServiceTest::context(['user_id' => (int) $user['id']]));
        $traffic = array_values(array_filter($result['items'], static fn (array $item): bool => $item['source'] === 'TomTom'));

        self::assertSame(['tomtom:c1', 'tomtom:w1'], array_column($traffic, 'id'));
        self::assertSame(TrafficIncident::CLOSURE, $traffic[0]['kind']);
        // No brackets in from/to: the road is roadNumbers, and "Exit 10" is where it starts.
        self::assertSame('Road closed · I-70', $traffic[0]['title']);
        self::assertSame('At Exit 10', $traffic[0]['detail']);
        self::assertNull($traffic[0]['delay_s'], 'A closure\'s 0 is not a delay');
        self::assertSame(420, $traffic[1]['delay_s']);
        self::assertStringContainsString('Delay about 7 min', $traffic[1]['detail']);
        self::assertSame(TomTomProvider::ATTRIBUTION, $result['traffic']['attribution']);
        self::assertSame(1, $result['traffic']['warnings']);

        foreach ($this->requested as $url) {
            self::assertStringContainsString('categoryFilter=1%2C7%2C8%2C9', $url);
            self::assertStringContainsString('timeValidityFilter=present', $url);
        }
    }

    public function testResultsAreCachedPerUserNoLongerThanTheResponseAllows(): void
    {
        $alice = (int) $this->createUser()['id'];
        $bob = (int) $this->createUser()['id'];
        $box = [[-112.05, 39.95, -111.95, 40.05]];

        $this->provider()->incidents($box, $alice, 'en-US', microtime(true) + 5);
        $asked = count($this->requested);
        $this->provider()->incidents($box, $alice, 'en-US', microtime(true) + 5);
        self::assertSame($asked, count($this->requested), 'Alice\'s second look is from her cache');

        $this->provider()->incidents($box, $bob, 'en-US', microtime(true) + 5);
        self::assertSame($asked * 2, count($this->requested), 'Bob is never served Alice\'s cached answer');

        // No Cache-Control: TomTom's terms allow no caching at all.
        $this->headers = [];
        $carol = (int) $this->createUser()['id'];
        $this->provider()->incidents($box, $carol, 'en-US', microtime(true) + 5);
        $this->provider()->incidents($box, $carol, 'en-US', microtime(true) + 5);
        self::assertSame($asked * 4, count($this->requested));
    }

    public function testAPlanFromDowntownToTheAirportAsksForEachTileOnce(): void
    {
        // As live: TomTom sends no Cache-Control, so nothing may be cached.
        $this->headers = [];
        $this->answer = [];
        $user = (int) $this->createUser()['id'];
        $plan = self::airportPlan();
        $perOption = array_map(static function (array $option): array {
            $line = \Keel\App\Services\LookAhead\RouteLine::fromRoute($option);

            return TomTomProvider::tiles(array_column($line->chunks(0, $line->total, 16000.0, 200.0), 'box'));
        }, $plan['options']);
        $distinct = array_values(array_unique(array_merge(...$perOption)));
        self::assertGreaterThan(count($distinct), count(array_merge(...$perOption)), 'The options share tiles');

        $planned = self::lookAhead($this->provider())->forPlan($plan, $user, 'Airport');

        $asked = $this->requestedTiles();
        sort($asked);
        sort($distinct);
        self::assertSame($distinct, $asked, 'Each distinct tile is asked for once, for all three options');

        foreach ($planned['options'] as $option) {
            self::assertTrue($option['look_ahead']['traffic']['available']);
        }

        // Shared in memory only: nothing was written to the cache.
        $rows = \Keel\Core\Database::connection()->prepare('SELECT COUNT(*) FROM provider_cache WHERE user_id = ?');
        $rows->execute([$user]);
        self::assertSame(0, (int) $rows->fetchColumn());
    }

    public function testTileReuseIsForOneRequestAndOneUserOnly(): void
    {
        $this->headers = [];
        $this->answer = [];
        $alice = (int) $this->createUser()['id'];
        $bob = (int) $this->createUser()['id'];
        $box = [[-112.05, 40.65, -111.95, 40.75]];

        // One request (one provider): asked once however many times it is needed.
        $provider = $this->provider();
        $provider->incidents($box, $alice, 'en-US', microtime(true) + 5);
        $provider->incidents($box, $alice, 'en-US', microtime(true) + 5);
        self::assertCount(1, $this->requested);

        // Another user, even in the same request, is asked for separately.
        $provider->incidents($box, $bob, 'en-US', microtime(true) + 5);
        self::assertCount(2, $this->requested);

        // The next request (a new provider, as each Look Ahead request gets) asks again.
        $this->provider()->incidents($box, $alice, 'en-US', microtime(true) + 5);
        self::assertCount(3, $this->requested);
        $first = \Keel\App\Services\LookAhead\LookAheadProviders::traffic();
        $second = \Keel\App\Services\LookAhead\LookAheadProviders::traffic();
        self::assertNotSame($first, $second, 'Every Look Ahead request gets its own provider');
    }

    public function testATileThatWasNeverSentIsNotLoggedAsATimeout(): void
    {
        $user = (int) $this->createUser()['id'];
        [$report, $log] = self::logged(fn (): TrafficReport => $this->provider()->incidents([[-112.05, 40.65, -111.95, 40.75]], $user, 'en-US', microtime(true) - 1));

        self::assertSame([], $this->requested);
        self::assertFalse($report->available);
        self::assertStringContainsString('not sent: the traffic time budget (TRAFFIC_TIMEOUT_MS) ran out first', $log);
        self::assertStringNotContainsString('status 0', $log);
    }

    public function testTheAffectedRoadIsTheBracketedNameAndTheEndsAreCrossStreets(): void
    {
        self::assertSame(['W 200 S', ['UT-68/S Redwood Rd', 'S 900 W']], TomTomProvider::where(['from' => 'UT-68/S Redwood Rd (W 200 S)', 'to' => 'S 900 W (W 200 S)']));
        self::assertSame(['N State St/US-89', ['UT-184/E 300 N', 'US-89/E North Temple/2nd Ave']], TomTomProvider::where(['from' => 'UT-184/E 300 N (N State St/US-89)', 'to' => 'US-89/E North Temple/2nd Ave (N State St/US-89)', 'roadNumbers' => ['UT-186']]));
        self::assertSame(['UT-224', ['N Moose Creek Rd', 'Guardsman Pass Rd']], TomTomProvider::where(['from' => 'N Moose Creek Rd', 'to' => 'Guardsman Pass Rd', 'roadNumbers' => ['UT-224']]));
        self::assertSame([null, ['Kilby Rd', 'Park City']], TomTomProvider::where(['from' => 'Kilby Rd', 'to' => 'Park City', 'roadNumbers' => []]));
        self::assertSame([null, []], TomTomProvider::where([]));
    }

    public function testTheW200SClosureIsOneItemWithTheRoadAsItsMainLine(): void
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/tomtom-w200s-closure.json'), true);
        $this->answer = $fixture['incidents'];
        $this->headers = [];
        $user = (int) $this->createUser()['id'];
        // East along W 200 S, from west of Redwood Rd to past 900 W.
        $line = new \Keel\App\Services\LookAhead\RouteLine([[40.7650, -111.9500], [40.7650, -111.9100]]);

        $result = self::lookAhead($this->provider())->build($line, 0.0, LookAheadServiceTest::context(['user_id' => $user]));
        $closures = array_values(array_filter($result['items'], static fn (array $item): bool => $item['kind'] === TrafficIncident::CLOSURE));

        self::assertCount(2, $closures, 'Three listings of the W 200 S closure are one item; the Orange St one is its own');
        [$orange, $w200s] = $closures;

        self::assertSame('Road closed · W 200 S', $w200s['title']);
        self::assertSame('Between UT-68/S Redwood Rd and S 900 W', $w200s['detail']);
        self::assertSame('W 200 S', $w200s['road']);
        self::assertSame(3, $w200s['incident_count']);
        self::assertNull($w200s['delay_s']);
        // Where the route first reaches it: Redwood Rd, about 935 m from the start.
        self::assertEqualsWithDelta(935, $w200s['along_m'], 25);

        self::assertSame('Road closed', $orange['title']);
        self::assertSame('Between Orange St and Montgomery St', $orange['detail']);
        self::assertSame(1, $orange['incident_count']);

        // The road works 1 km north are not on the route.
        self::assertSame(2, $result['traffic']['count']);
    }

    public function testCacheLifetimeComesFromTheResponse(): void
    {
        self::assertSame(60, TomTomProvider::maxAge(['cache-control' => 'public, max-age=60']));
        self::assertSame(0, TomTomProvider::maxAge(['cache-control' => 'no-store']));
        self::assertSame(0, TomTomProvider::maxAge([]));
    }

    public function testBoxesSnapToAGridAndStayUnderTheAreaLimit(): void
    {
        $tiles = TomTomProvider::tiles([[-111.93, 40.71, -111.88, 40.76], [-111.91, 40.72, -111.87, 40.75]]);
        self::assertSame(['-112.0,40.7,-111.8,40.8'], $tiles);

        // A box of about 2 degrees square (~37,000 km²) is split until each piece fits.
        foreach (TomTomProvider::tiles([[-113.0, 39.0, -111.0, 41.0]]) as $tile) {
            [$minLng, $minLat, $maxLng, $maxLat] = array_map('floatval', explode(',', $tile));
            $area = ($maxLng - $minLng) * 111.32 * cos(deg2rad(($minLat + $maxLat) / 2)) * ($maxLat - $minLat) * 111.32;
            self::assertLessThanOrEqual(TomTomProvider::MAX_BOX_KM2, $area);
        }
    }

    public function testDuringADriveTomTomIsUsedOnlyWhenLicensedForNavigation(): void
    {
        self::assertFalse($this->provider()->allowedInNavigation());
        self::assertTrue($this->provider(navigation: true)->allowedInNavigation());

        $user = $this->createUser();
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), new FakeWeatherProvider(), $this->provider());
        $result = $service->build(CorridorServiceTest::road(40), 0.0, LookAheadServiceTest::context(['user_id' => (int) $user['id'], 'mode' => LookAheadService::NAVIGATION]));

        self::assertFalse($result['traffic']['enabled']);
        self::assertSame([], $this->requested);
    }
}
