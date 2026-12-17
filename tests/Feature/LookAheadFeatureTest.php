<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\User;
use Keel\App\Models\Vehicle;
use Keel\App\Services\LookAhead\LookAheadProviders;
use Keel\App\Services\Routing\Maneuver;
use Keel\App\Services\Routing\Polyline;
use Keel\App\Services\Routing\RouteResult;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\App\Services\Traffic\TrafficIncident;
use Keel\App\Services\Weather\WeatherEvent;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeRoutingProvider;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;
use Tests\TestCase;

/**
 * Look Ahead through the app: on POST /api/routes before a drive, and from
 * GET /api/navigation/{id}/lookahead during one. The fake route runs from Salt Lake City to
 * Park City in a straight line, about 22 miles.
 */
class LookAheadFeatureTest extends TestCase
{
    private const SLC = ['lat' => 40.7608, 'lng' => -111.891, 'label' => 'Salt Lake City'];
    private const PARK_CITY = ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City'];

    protected function setUp(): void
    {
        parent::setUp();

        $fake = new FakeRoutingProvider();
        $fake->addRoute(2157, 53300, static fn (float $d): float => 1300 + min($d, 15000) * 0.06, ['hasHighway' => true]);
        $fake->addRoute(2772, 54100, static fn (float $d): float => 1300 + min($d, 30000) * 0.01, ['hasHighway' => true]);
        RoutingProviders::useForTesting($fake);
    }

    protected function tearDown(): void
    {
        foreach (['APP_ENV' => 'testing', 'LOOKAHEAD_SIMULATION' => 'false', 'LOOKAHEAD_RATE_LIMIT_PER_MINUTE' => '30'] as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        parent::tearDown();
    }

    /** A point on the fake route, $fraction of the way along. */
    private static function along(float $fraction, float $northM = 0.0): array
    {
        return [
            40.76 + (40.65 - 40.76) * $fraction + $northM / 111195,
            -111.89 + (-111.50 + 111.89) * $fraction,
        ];
    }

    private function useFakes(?FakeWeatherProvider $weather = null, ?FakeTrafficProvider $traffic = null, ?FakePlaceSource $places = null): void
    {
        [$lat, $lng] = self::along(0.3);
        LookAheadProviders::useForTesting(
            $weather ?? new FakeWeatherProvider([new WeatherEvent('w1', 'precipitation', 'Heavy snow', '80% chance around 3 PM.', 'warning', $lat, $lng, null, 'Heavy snow expected')]),
            $traffic,
            $places ?? (new FakePlaceSource())->add('fuel', ...self::along(0.5, 200)),
        );
    }

    private function headers(): array
    {
        return ['X-CSRF-Token' => $this->csrfToken()];
    }

    private function plan(int $vehicleId): array
    {
        $response = $this->postJson('/api/routes', [
            'origin' => ['lat' => self::SLC['lat'], 'lng' => self::SLC['lng']],
            'destination' => ['lat' => self::PARK_CITY['lat'], 'lng' => self::PARK_CITY['lng'], 'label' => 'Park City'],
            'vehicle_id' => $vehicleId,
        ], $this->headers());

        self::assertSame(200, $response->status, $response->body);

        return $response->json();
    }

    /** @return array{0: int, 1: int} user id, drive id */
    private function startedDrive(string $type = 'car'): array
    {
        $user = $this->actingAs();
        $size = ['length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500];
        $vehicleId = Vehicle::create((int) $user['id'], ['name' => 'Mine', 'type' => $type] + $size, true);
        $option = $this->plan($vehicleId)['options'][0];
        $response = $this->postJson('/api/navigation/start', [
            'origin' => self::SLC,
            'destination' => self::PARK_CITY,
            'vehicle_id' => $vehicleId,
            'label' => $option['label'],
            'polyline' => $option['polyline'],
        ], $this->headers());

        self::assertSame(201, $response->status, $response->body);

        return [(int) $user['id'], (int) $response->json()['session']['id']];
    }

    public function testEachRouteOptionCarriesItsLookAheadAndSummaries(): void
    {
        $this->useFakes(traffic: new FakeTrafficProvider([new TrafficIncident('t1', TrafficIncident::CLOSURE, 'Closed', [self::along(0.6)])]));
        $user = $this->actingAs();
        $vehicleId = Vehicle::create((int) $user['id'], ['name' => 'Car', 'type' => 'car', 'length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500], true);

        $plan = $this->plan($vehicleId);
        $lookAhead = $plan['options'][0]['look_ahead'];

        self::assertSame(['items', 'weather', 'traffic', 'notes'], array_keys($lookAhead));
        self::assertSame(['Heavy snow', 'Fuel station', 'Road closed', 'Park City'], array_column($lookAhead['items'], 'title'));
        self::assertSame(1, $lookAhead['weather']['warnings']);
        self::assertSame('Heavy snow', $lookAhead['weather']['worst']['title']);
        self::assertSame(1, $lookAhead['traffic']['warnings']);
        self::assertSame('Road closed', $lookAhead['traffic']['worst']['title']);
        self::assertSame([], $lookAhead['notes']);
        self::assertArrayNotHasKey('maneuvers', $plan['options'][0]);

        $distances = array_column($lookAhead['items'], 'distance_ahead_m');
        $sorted = $distances;
        sort($sorted);
        self::assertSame($sorted, $distances);
    }

    public function testRoutingSucceedsWhenTheWeatherTimesOutAndTrafficIsNotSetUp(): void
    {
        $this->useFakes(weather: FakeWeatherProvider::down());
        $user = $this->actingAs();
        $vehicleId = Vehicle::create((int) $user['id'], ['name' => 'Car', 'type' => 'car', 'length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500], true);

        $lookAhead = $this->plan($vehicleId)['options'][0]['look_ahead'];

        self::assertFalse($lookAhead['weather']['available']);
        self::assertSame(['Some info unavailable'], $lookAhead['notes']);
        // No key, no traffic: nothing shown, and that is not an error.
        self::assertFalse($lookAhead['traffic']['enabled']);
        self::assertSame(['Fuel station', 'Park City'], array_column($lookAhead['items'], 'title'));
    }

    public function testADriveGetsItsLookAheadFromProgressAlone(): void
    {
        $this->useFakes();
        [, $sessionId] = $this->startedDrive();

        $response = $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=10000");

        self::assertSame(200, $response->status, $response->body);
        $data = $response->json();
        self::assertSame(10000.0, (float) $data['progress_m']);
        self::assertSame(0, $data['reroute_count']);
        // The snow at 30% of the way (~11 km) is about 1 km ahead now; the destination is last.
        self::assertSame('Heavy snow', $data['items'][0]['title']);
        self::assertEqualsWithDelta(1500, $data['items'][0]['distance_ahead_m'], 1200);
        self::assertSame('destination', end($data['items'])['kind']);
    }

    public function testCoordinatesAreRefused(): void
    {
        $this->useFakes();
        [, $sessionId] = $this->startedDrive();

        foreach (['lat=40.7&lng=-111.8&progress_m=10', 'progress_m=10&position=40.7,-111.8', 'progress_m=10&lng=-111.8'] as $query) {
            $response = $this->getJson("/api/navigation/{$sessionId}/lookahead?{$query}");
            self::assertSame(422, $response->status, $query);
        }

        self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=far")->status);
        self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/lookahead")->status);
    }

    public function testADriveRefreshCanLeaveTrafficOutButNothingElseCanBeSent(): void
    {
        $traffic = new FakeTrafficProvider([new TrafficIncident('t1', TrafficIncident::CLOSURE, 'Closed', [self::along(0.6)])]);
        $this->useFakes(traffic: $traffic);
        [, $sessionId] = $this->startedDrive();
        $planned = $traffic->calls;

        $without = $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=1000&traffic=0");
        self::assertSame(200, $without->status, $without->body);
        self::assertFalse($without->json()['traffic']['refreshed']);
        self::assertNotContains('closure', array_column($without->json()['items'], 'kind'));
        self::assertSame($planned, $traffic->calls, 'traffic=0 asks the provider nothing');

        $with = $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=1000&traffic=1");
        self::assertTrue($with->json()['traffic']['refreshed']);
        self::assertContains('closure', array_column($with->json()['items'], 'kind'));
        self::assertSame($planned + 1, $traffic->calls);

        // Without the parameter, traffic comes as before.
        self::assertTrue($this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=1000")->json()['traffic']['refreshed']);

        foreach (['progress_m=10&traffic=2', 'progress_m=10&traffic=yes', 'progress_m=10&traffic=1&lat=40.7'] as $query) {
            self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/lookahead?{$query}")->status, $query);
        }
    }

    public function testTheDrivingViewKnowsHowOftenToAskForTraffic(): void
    {
        $this->useFakes();
        [, $sessionId] = $this->startedDrive();

        self::assertStringContainsString('&quot;traffic_refresh_minutes&quot;:10', $this->get("/navigate/{$sessionId}")->body);

        $_ENV['TRAFFIC_DRIVE_REFRESH_MINUTES'] = '15';

        try {
            self::assertStringContainsString('&quot;traffic_refresh_minutes&quot;:15', $this->get("/navigate/{$sessionId}")->body);
        } finally {
            unset($_ENV['TRAFFIC_DRIVE_REFRESH_MINUTES']);
        }
    }

    public function testAnotherUsersDriveIsNotFound(): void
    {
        $this->useFakes();
        [, $sessionId] = $this->startedDrive();
        $_ENV['LOOKAHEAD_SIMULATION'] = $_SERVER['LOOKAHEAD_SIMULATION'] = 'true';

        $this->actingAs();
        self::assertSame(404, $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->status);
        self::assertSame(404, $this->postJson("/api/navigation/{$sessionId}/lookahead/simulate", ['kind' => 'incident', 'progress_m' => 0], $this->headers())->status);
    }

    public function testAnEndedDriveHasNoLookAhead(): void
    {
        $this->useFakes();
        [$userId, $sessionId] = $this->startedDrive();
        NavigationSession::end($sessionId, $userId, 'completed', 100);

        self::assertSame(409, $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->status);
    }

    public function testLookAheadIsRateLimitedPerUser(): void
    {
        $this->useFakes();
        $_ENV['LOOKAHEAD_RATE_LIMIT_PER_MINUTE'] = $_SERVER['LOOKAHEAD_RATE_LIMIT_PER_MINUTE'] = '2';
        [, $sessionId] = $this->startedDrive();

        self::assertSame(200, $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->status);
        self::assertSame(200, $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->status);
        self::assertSame(429, $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->status);
    }

    public function testAfterARerouteLookAheadFollowsTheNewRoute(): void
    {
        $this->useFakes();
        [$userId, $sessionId] = $this->startedDrive();
        $before = $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->json();

        // The reroute comes back by a different, longer way.
        $detour = new RouteResult(Polyline::encode([[40.70, -111.80], [40.68, -111.70], [40.6461, -111.498]]), 30000, 1500, maneuvers: [
            new Maneuver('start', 'Head east.', null, 'Head east.', null, [], 30000, 1500, 0, 2),
            new Maneuver('destination', 'You have arrived.', null, 'You have arrived.', null, [], 0, 0, 2, 2),
        ]);
        RoutingProviders::useForTesting(new FakeRoutingProvider([$detour]));
        $reroute = $this->postJson("/api/navigation/{$sessionId}/reroute", ['lat' => 40.70, 'lng' => -111.80, 'heading' => 90, 'speed' => 20], $this->headers());
        self::assertSame(200, $reroute->status, $reroute->body);

        $stored = NavigationSession::route(NavigationSession::findForUser($sessionId, $userId));
        self::assertSame($reroute->json()['route']['polyline'], $stored['polyline']);

        $after = $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->json();
        self::assertSame(1, $after['reroute_count']);
        self::assertEqualsWithDelta(35000, end($before['items'])['distance_ahead_m'], 1000);
        // The new route from the reroute point is about 27 km: Look Ahead measures that one.
        self::assertEqualsWithDelta(27500, end($after['items'])['distance_ahead_m'], 1500);
    }

    public function testTheSimulatorInjectsOnlyWhenEnabledAndOutsideProduction(): void
    {
        $this->useFakes(weather: new FakeWeatherProvider());
        [, $sessionId] = $this->startedDrive();
        $inject = fn (string $kind): \Tests\Support\TestResponse => $this->postJson("/api/navigation/{$sessionId}/lookahead/simulate", ['kind' => $kind, 'progress_m' => 0], $this->headers());

        self::assertSame(404, $inject('incident')->status);

        $_ENV['LOOKAHEAD_SIMULATION'] = $_SERVER['LOOKAHEAD_SIMULATION'] = 'true';
        $response = $inject('incident');
        self::assertSame(201, $response->status, $response->body);
        $closures = array_values(array_filter($response->json()['items'], static fn (array $item): bool => $item['kind'] === 'closure'));
        self::assertCount(1, $closures);
        self::assertSame('Simulator', $closures[0]['source']);

        $weather = array_values(array_filter($inject('weather')->json()['items'], static fn (array $item): bool => $item['kind'] === 'weather'));
        self::assertSame('Heavy rain', $weather[0]['title']);
        self::assertSame(422, $inject('meteor')->status);

        // Both stay with the drive: a plain refresh still has them.
        $kinds = array_column($this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0")->json()['items'], 'kind');
        self::assertContains('closure', $kinds);
        self::assertContains('weather', $kinds);

        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
        self::assertSame(404, $inject('incident')->status);
    }

    public function testSpokenAlertsCanBeTurnedOffAndTheDrivingViewKnows(): void
    {
        $this->useFakes();
        [$userId, $sessionId] = $this->startedDrive();

        self::assertStringContainsString('&quot;spoken_alerts&quot;:true', $this->get("/navigate/{$sessionId}")->body);

        $response = $this->post('/settings/spoken-alerts', ['spoken_alerts' => 'off', '_csrf' => $this->csrfToken()]);
        self::assertSame(302, $response->status);
        self::assertSame(0, (int) User::find($userId)['spoken_alerts']);
        self::assertStringContainsString('&quot;spoken_alerts&quot;:false', $this->get("/navigate/{$sessionId}")->body);
        self::assertStringContainsString('Spoken alerts', $this->get('/vehicles')->body);
    }

    public function testSpokenCategoriesDefaultToConstructionTruckStopsFuelGapsAndRestAreasAndCanBeChosen(): void
    {
        $this->useFakes();
        [$userId, $sessionId] = $this->startedDrive();

        self::assertSame(['construction', 'truck_stops', 'fuel_gaps', 'rest_areas'], User::spokenCategories(User::find($userId)));
        self::assertStringContainsString('&quot;spoken_categories&quot;:[&quot;construction&quot;,&quot;truck_stops&quot;,&quot;fuel_gaps&quot;,&quot;rest_areas&quot;]', $this->get("/navigate/{$sessionId}")->body);

        $response = $this->post('/settings/spoken-categories', ['categories' => ['rest_areas', 'construction', 'campgrounds'], '_csrf' => $this->csrfToken()]);
        self::assertSame(302, $response->status);
        self::assertSame(['construction', 'rest_areas', 'campgrounds'], User::spokenCategories(User::find($userId)));
        self::assertStringContainsString('&quot;spoken_categories&quot;:[&quot;construction&quot;,&quot;rest_areas&quot;,&quot;campgrounds&quot;]', $this->get("/navigate/{$sessionId}")->body);

        // None at all is a choice too; an unknown one is refused and changes nothing.
        $this->post('/settings/spoken-categories', ['_csrf' => $this->csrfToken()]);
        self::assertSame([], User::spokenCategories(User::find($userId)));
        self::assertSame(422, $this->post('/settings/spoken-categories', ['categories' => ['weather'], '_csrf' => $this->csrfToken()])->status);
        self::assertSame([], User::spokenCategories(User::find($userId)));

        $page = $this->get('/vehicles')->body;
        self::assertStringContainsString('name="categories[]" value="truck_stops"', $page);
    }

    public function testTheDrivingViewGetsTheVehiclesIconAndColor(): void
    {
        $this->useFakes();
        [$userId, $sessionId] = $this->startedDrive();
        \Keel\Core\Database::connection()->prepare('UPDATE vehicles SET icon_color = ? WHERE user_id = ?')->execute(['orange', $userId]);

        $body = $this->get("/navigate/{$sessionId}")->body;

        self::assertMatchesRegularExpression('/&quot;icon&quot;:&quot;vi-[a-z-]+&quot;,&quot;icon_color&quot;:&quot;orange&quot;/', $body);
        self::assertStringContainsString('<symbol id="vi-rv"', $body);
        self::assertStringContainsString('data-upnext', $body);
        self::assertStringContainsString('data-ask', $body);
        self::assertStringNotContainsString('data-lookahead-chip', $body);
    }
}
