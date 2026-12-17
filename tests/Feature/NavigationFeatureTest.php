<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\RoutePreference;
use Keel\App\Models\SavedRoute;
use Keel\App\Models\User;
use Keel\App\Models\Vehicle;
use Keel\App\Services\NavigationService;
use Keel\App\Services\Routing\RoutingException;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\App\Services\Routing\ValhallaProvider;
use Keel\Core\Database;
use Tests\Support\FakeRoutingProvider;
use Tests\Support\TestResponse;
use Tests\TestCase;

class NavigationFeatureTest extends TestCase
{
    private const SLC = ['lat' => 40.7608, 'lng' => -111.891, 'label' => 'Salt Lake City'];
    private const PARK_CITY = ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City'];

    /** Somewhere in Parleys Canyon, where a driver might miss the exit. */
    private const POSITION = ['lat' => 40.716123, 'lng' => -111.768456];

    private FakeRoutingProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeRoutingProvider();
        $this->fake->addRoute(2157, 53300, static fn (float $d): float => 1300 + min($d, 15000) * 0.06, ['hasHighway' => true]);
        $this->fake->addRoute(2772, 54100, static fn (float $d): float => 1300 + min($d, 30000) * 0.01, ['hasHighway' => true]);
        RoutingProviders::useForTesting($this->fake);
    }

    protected function tearDown(): void
    {
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';

        parent::tearDown();
    }

    private function vehicle(int $userId, string $type = 'car'): int
    {
        $size = $type === 'rv'
            ? ['length_m' => 10.7, 'width_m' => 2.6, 'height_m' => 3.81, 'weight_kg' => 10000, 'axle_count' => 2, 'axle_load_kg' => 6500]
            : ['length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500];

        return Vehicle::create($userId, ['name' => $type === 'rv' ? 'My RV' : 'My Car', 'type' => $type] + $size, true);
    }

    private function headers(): array
    {
        return ['X-CSRF-Token' => $this->csrfToken()];
    }

    private function plan(int $vehicleId): array
    {
        $response = $this->postJson('/api/routes', [
            'origin' => ['lat' => self::SLC['lat'], 'lng' => self::SLC['lng']],
            'destination' => ['lat' => self::PARK_CITY['lat'], 'lng' => self::PARK_CITY['lng']],
            'vehicle_id' => $vehicleId,
        ], $this->headers());

        self::assertSame(200, $response->status, $response->body);

        return $response->json();
    }

    private function startFromPlan(int $vehicleId, array $option, array $overrides = []): TestResponse
    {
        return $this->postJson('/api/navigation/start', $overrides + [
            'origin' => self::SLC,
            'destination' => self::PARK_CITY,
            'vehicle_id' => $vehicleId,
            'label' => $option['label'],
            'polyline' => $option['polyline'],
        ], $this->headers());
    }

    /** Signs a user in with a car, plans, starts, and returns [user id, session id, start JSON]. */
    private function startedDrive(string $type = 'car'): array
    {
        $user = $this->actingAs();
        $vehicleId = $this->vehicle((int) $user['id'], $type);
        $response = $this->startFromPlan($vehicleId, $this->plan($vehicleId)['options'][0]);

        self::assertSame(201, $response->status, $response->body);

        return [(int) $user['id'], (int) $response->json()['session']['id'], $response->json()];
    }

    private function reroute(int $sessionId, array $body = []): TestResponse
    {
        return $this->postJson("/api/navigation/{$sessionId}/reroute", $body + self::POSITION + ['heading' => 92.4, 'speed' => 26.8], $this->headers());
    }

    private function backdateReroute(int $sessionId): void
    {
        Database::connection()->prepare('UPDATE navigation_sessions SET last_reroute_at = NOW(3) - INTERVAL 11 SECOND WHERE id = ?')->execute([$sessionId]);
    }

    public function testTheMapNoLongerReceivesTurnByTurnSteps(): void
    {
        $user = $this->actingAs();
        $plan = $this->plan($this->vehicle((int) $user['id']));

        self::assertArrayNotHasKey('maneuvers', $plan['options'][0]);
    }

    public function testStartingFromTheMapOpensADriveOnTheRouteWaypointPlanned(): void
    {
        [$userId, $sessionId, $json] = $this->startedDrive();

        self::assertSame('/navigate/' . $sessionId, $json['url']);
        self::assertSame('active', $json['session']['status']);
        self::assertSame(['start', 'destination'], array_column($json['route']['maneuvers'], 'type'));
        self::assertSame('Drive east on Route 1.', $json['route']['maneuvers'][0]['verbal_pre']);
        self::assertSame(53300.0, (float) $json['route']['distance_m']);
        self::assertCount(1, $this->fake->routeRequests, 'Starting planned again from the cache.');

        $session = NavigationSession::findForUser($sessionId, $userId);
        self::assertSame('Park City', $session['destination_label']);
        self::assertEqualsWithDelta(40.6461, (float) $session['destination_lat'], 0.000001);
        self::assertSame(0, (int) $session['reroute_count']);
        self::assertNull($session['ended_at']);

        $preferences = NavigationSession::preferences($session);
        self::assertSame('fastest', $preferences['personality']);
        self::assertSame('imperial', $preferences['unit_system']);
        // The same route, give or take JSON writing 53300.0 back as 53300.
        self::assertEquals($json['route'], NavigationSession::route($session));
    }

    public function testARouteThatNoLongerMatchesDoesNotStart(): void
    {
        $user = $this->actingAs();
        $vehicleId = $this->vehicle((int) $user['id']);
        $option = $this->plan($vehicleId)['options'][0];

        $response = $this->startFromPlan($vehicleId, $option, ['polyline' => $option['polyline'] . 'A']);

        self::assertSame(409, $response->status);
        self::assertSame('changed', $response->json()['reason']);
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM navigation_sessions')->fetchColumn());
    }

    public function testAnotherUsersVehicleOrSavedRouteCannotStartADrive(): void
    {
        $owner = $this->createUser();
        $theirVehicle = $this->vehicle((int) $owner['id']);
        $theirRoute = SavedRoute::create((int) $owner['id'], ['vehicle_id' => $theirVehicle, 'name' => 'Theirs', 'provider' => 'fake', 'polyline' => 'abc', 'distance_m' => 1, 'duration_s' => 1]);

        $user = $this->actingAs();
        $mine = $this->vehicle((int) $user['id']);
        $option = $this->plan($mine)['options'][0];

        self::assertSame(404, $this->startFromPlan($theirVehicle, $option)->status);
        self::assertSame(404, $this->postJson('/api/navigation/start', ['saved_route_id' => $theirRoute], $this->headers())->status);
    }

    public function testStartingAgainAbandonsTheDriveLeftOpen(): void
    {
        [$userId, $first] = $this->startedDrive();
        $vehicleId = (int) Vehicle::activeForUser($userId)['id'];
        $second = (int) $this->startFromPlan($vehicleId, $this->plan($vehicleId)['options'][0])->json()['session']['id'];

        self::assertSame('abandoned', NavigationSession::findForUser($first, $userId)['status']);
        self::assertNull(NavigationSession::findForUser($first, $userId)['route_json']);
        self::assertSame('active', NavigationSession::findForUser($second, $userId)['status']);
    }

    public function testASavedRouteWithStepsIsDrivenAsSaved(): void
    {
        $user = $this->actingAs();
        $vehicleId = $this->vehicle((int) $user['id']);
        $option = $this->plan($vehicleId)['options'][1];
        $saved = $this->postJson('/api/saved-routes', ['origin' => self::SLC, 'destination' => self::PARK_CITY, 'vehicle_id' => $vehicleId, 'label' => $option['label'], 'polyline' => $option['polyline']], $this->headers());
        $savedId = (int) $saved->json()['id'];
        $summary = json_decode(SavedRoute::findForUser($savedId, (int) $user['id'])['summary_json'], true);

        self::assertSame('imperial', $summary['unit_system']);
        self::assertCount(2, $summary['option']['maneuvers'], 'Saved routes keep their steps.');

        $requestsBefore = count($this->fake->routeRequests);
        $response = $this->postJson('/api/navigation/start', ['saved_route_id' => $savedId], $this->headers());

        self::assertSame(201, $response->status, $response->body);
        self::assertSame($option['polyline'], $response->json()['route']['polyline']);
        self::assertArrayNotHasKey('replanned', $response->json()['route']);
        self::assertCount($requestsBefore, $this->fake->routeRequests);
        self::assertSame($savedId, (int) NavigationSession::findForUser((int) $response->json()['session']['id'], (int) $user['id'])['saved_route_id']);
    }

    public function testASavedRouteFromBeforeNavigationIsPlannedAgain(): void
    {
        $user = $this->actingAs();
        $vehicleId = $this->vehicle((int) $user['id']);
        $savedId = SavedRoute::create((int) $user['id'], [
            'vehicle_id' => $vehicleId,
            'name' => 'To Park City',
            'provider' => 'valhalla',
            'request' => ['origin' => self::SLC, 'destination' => self::PARK_CITY, 'vehicle_id' => $vehicleId, 'personality' => 'fastest'],
            'summary' => ['option' => ['label' => 'vehicle_friendly', 'polyline' => 'old'], 'notices' => []],
            'polyline' => 'old',
            'distance_m' => 54100,
            'duration_s' => 2772,
        ]);

        $response = $this->postJson('/api/navigation/start', ['saved_route_id' => $savedId], $this->headers());
        $route = $response->json()['route'];

        self::assertSame(201, $response->status, $response->body);
        self::assertTrue($route['replanned']);
        self::assertSame('vehicle_friendly', $route['label'], 'The same kind of route as was saved.');
        self::assertCount(2, $route['maneuvers']);
        self::assertCount(1, $this->fake->routeRequests);
    }

    /** Saves a route whose start was the user's own location, and returns [user id, vehicle id, saved id, option]. */
    private function savedFromDevice(): array
    {
        $user = $this->actingAs();
        $userId = (int) $user['id'];
        $vehicleId = $this->vehicle($userId);
        $option = $this->plan($vehicleId)['options'][1];
        $saved = $this->postJson('/api/saved-routes', [
            'origin' => ['lat' => self::SLC['lat'], 'lng' => self::SLC['lng'], 'label' => 'Your location'],
            'destination' => self::PARK_CITY,
            'vehicle_id' => $vehicleId,
            'label' => $option['label'],
            'polyline' => $option['polyline'],
            'origin_source' => 'device',
        ], $this->headers());

        self::assertSame(201, $saved->status, $saved->body);

        return [$userId, $vehicleId, (int) $saved->json()['id'], $option];
    }

    public function testASavedRouteFromTheUsersLocationIsPlannedFreshFromWhereTheDeviceIsNow(): void
    {
        [$userId, $vehicleId, $savedId, $option] = $this->savedFromDevice();
        // Saved with Fastest; the user's preference has changed since.
        RoutePreference::savePersonality($userId, 'easy');
        $before = count($this->fake->routeRequests);

        $response = $this->postJson('/api/navigation/start', ['saved_route_id' => $savedId, 'position' => self::POSITION], $this->headers());

        self::assertSame(201, $response->status, $response->body);
        $route = $response->json()['route'];
        self::assertTrue($route['from_here']);
        self::assertTrue($route['replanned']);
        self::assertSame($option['label'], $route['label'], 'The same kind of route as was saved.');
        self::assertSame(['start', 'destination'], array_column($route['maneuvers'], 'type'));
        self::assertSame('/navigate/' . $response->json()['session']['id'], $response->json()['url'], 'The usual pre-drive card comes next.');

        // One fresh plan: from where the device is, to the saved destination, for the saved
        // route's vehicle and with the preferences it was saved with.
        self::assertCount($before + 1, $this->fake->routeRequests);
        $request = $this->fake->routeRequests[$before];
        self::assertSame(self::POSITION['lat'], $request->originLat);
        self::assertSame(self::POSITION['lng'], $request->originLng);
        self::assertSame(self::PARK_CITY['lat'], $request->destinationLat);
        self::assertSame(self::PARK_CITY['lng'], $request->destinationLng);
        self::assertSame('car', $request->vehicleType);
        self::assertSame(1.5, $request->heightM);
        self::assertSame('fastest', $request->personality);

        $session = NavigationSession::findForUser((int) $response->json()['session']['id'], $userId);
        self::assertSame($savedId, (int) $session['saved_route_id']);
        self::assertSame($vehicleId, (int) $session['vehicle_id']);
        self::assertSame('Park City', $session['destination_label']);
        self::assertSame('fastest', NavigationSession::preferences($session)['personality'], 'Reroutes keep the saved preferences too.');

        // The position planned the route and was not kept.
        self::assertStringNotContainsString('40.716123', (string) json_encode($session));
        self::assertStringNotContainsString('-111.768456', (string) json_encode($session));
    }

    public function testASavedRouteFromTheUsersLocationNeedsThePositionToStart(): void
    {
        [$userId, , $savedId] = $this->savedFromDevice();
        $before = count($this->fake->routeRequests);

        foreach ([null, ['lat' => 'here'], ['lat' => 91, 'lng' => 0], ['lng' => -111.8]] as $position) {
            $response = $this->postJson('/api/navigation/start', ['saved_route_id' => $savedId] + ($position === null ? [] : ['position' => $position]), $this->headers());

            self::assertSame(422, $response->status, $response->body);
            self::assertSame('needs_position', $response->json()['reason']);
        }

        self::assertCount($before, $this->fake->routeRequests, 'Nothing is planned without a position.');
        self::assertNull(NavigationSession::activeIdForUser($userId), 'No drive is opened.');
    }

    public function testASavedRouteFromAPickedPlaceStartsAsSavedWhateverPositionIsSent(): void
    {
        $user = $this->actingAs();
        $vehicleId = $this->vehicle((int) $user['id']);
        $option = $this->plan($vehicleId)['options'][1];
        $saved = $this->postJson('/api/saved-routes', ['origin' => self::SLC, 'destination' => self::PARK_CITY, 'vehicle_id' => $vehicleId, 'label' => $option['label'], 'polyline' => $option['polyline']], $this->headers());
        $before = count($this->fake->routeRequests);

        $response = $this->postJson('/api/navigation/start', ['saved_route_id' => (int) $saved->json()['id'], 'position' => self::POSITION], $this->headers());

        self::assertSame(201, $response->status, $response->body);
        self::assertSame($option['polyline'], $response->json()['route']['polyline']);
        self::assertArrayNotHasKey('from_here', $response->json()['route']);
        self::assertArrayNotHasKey('replanned', $response->json()['route']);
        self::assertCount($before, $this->fake->routeRequests, 'Not planned again: the saved route is driven.');
    }

    public function testRerouteSendsTheHeadingAndCountsOnlyWhatItKeeps(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        $before = count($this->fake->routeRequests);

        $response = $this->reroute($sessionId);

        self::assertSame(200, $response->status, $response->body);
        self::assertSame(1, $response->json()['reroute_count']);
        self::assertSame(['start', 'destination'], array_column($response->json()['route']['maneuvers'], 'type'));

        $request = $this->fake->routeRequests[$before];
        self::assertSame(self::POSITION['lat'], $request->originLat);
        self::assertSame(92.4, $request->originHeading);
        self::assertSame(0, $request->alternates);
        self::assertSame(40.6461, $request->destinationLat);
        self::assertSame('imperial', $request->unitSystem);

        // What Valhalla receives for it: a heading and a tolerance on the origin.
        $body = (new ValhallaProvider('http://valhalla.test'))->routeBody($request);
        self::assertSame(92, $body['locations'][0]['heading']);
        self::assertSame(ValhallaProvider::HEADING_TOLERANCE, $body['locations'][0]['heading_tolerance']);

        // The position was used and forgotten: nothing in the row holds it.
        $row = json_encode(NavigationSession::findForUser($sessionId, $userId));
        self::assertStringNotContainsString('40.716123', $row);
        self::assertStringNotContainsString('-111.768456', $row);
    }

    public function testADriveAndItsReroutesCarryThePostedSpeedLimits(): void
    {
        $this->fake->speedLimits = [[0, 1, 105]];

        [$userId, $sessionId, $json] = $this->startedDrive('rv');

        self::assertSame([[0, 1, 105]], $json['route']['speed_limits']);
        self::assertSame([$json['route']['polyline'], 'rv'], $this->fake->speedLimitRequests[0], 'Walked with the drive\'s vehicle.');
        self::assertSame([[0, 1, 105]], NavigationSession::route(NavigationSession::findForUser($sessionId, $userId))['speed_limits']);

        $this->fake->speedLimits = [[0, 1, 89]];
        $response = $this->reroute($sessionId);

        self::assertSame(200, $response->status, $response->body);
        self::assertSame([[0, 1, 89]], $response->json()['route']['speed_limits'], 'A new route, its own limits.');
        self::assertSame([[0, 1, 89]], NavigationSession::route(NavigationSession::findForUser($sessionId, $userId))['speed_limits']);

        $page = $this->get("/navigate/{$sessionId}");
        self::assertStringContainsString('"speed_limits":[[0,1,89]]', html_entity_decode($page->body));
        self::assertCount(2, $this->fake->speedLimitRequests, 'The driving view reuses the limits it has.');
    }

    public function testADriveStartsWithoutSpeedLimitsWhenTheEngineCantSayAndTheViewTriesAgain(): void
    {
        $this->fake->speedLimitFailure = RoutingException::unavailable();

        [$userId, $sessionId, $json] = $this->startedDrive();

        self::assertArrayNotHasKey('speed_limits', $json['route'], 'The drive starts anyway.');

        $this->fake->speedLimitFailure = null;
        $this->fake->speedLimits = [[0, 1, 56]];
        $page = $this->get("/navigate/{$sessionId}");

        self::assertSame(200, $page->status);
        self::assertStringContainsString('"speed_limits":[[0,1,56]]', html_entity_decode($page->body));
        self::assertSame([[0, 1, 56]], NavigationSession::route(NavigationSession::findForUser($sessionId, $userId))['speed_limits'], 'Kept for the next load.');
    }

    public function testAddingSpeedLimitsNeverUndoesARerouteThatCameInMeanwhile(): void
    {
        $this->fake->speedLimitFailure = RoutingException::unavailable();
        [$userId, $sessionId] = $this->startedDrive();
        $read = NavigationSession::findForUser($sessionId, $userId);

        // A reroute lands between the driving view reading the route and adding limits to it.
        $rerouted = ['polyline' => 'rerouted', 'maneuvers' => []] + NavigationSession::route($read);
        NavigationSession::updateRoute($sessionId, $userId, $rerouted);

        $this->fake->speedLimitFailure = null;
        $this->fake->speedLimits = [[0, 1, 56]];
        $shown = (new NavigationService())->routeForView($userId, $read, NavigationSession::route($read), 'car');

        self::assertSame([[0, 1, 56]], $shown['speed_limits']);
        self::assertEquals($rerouted, NavigationSession::route(NavigationSession::findForUser($sessionId, $userId)), 'The reroute stands.');
    }

    public function testRerouteIsLimitedToOnceInTenSeconds(): void
    {
        [$userId, $sessionId] = $this->startedDrive();

        self::assertSame(200, $this->reroute($sessionId)->status);

        $tooSoon = $this->reroute($sessionId);
        self::assertSame(429, $tooSoon->status);
        self::assertSame('too_soon', $tooSoon->json()['reason']);
        self::assertGreaterThanOrEqual(1, $tooSoon->json()['retry_after']);
        self::assertLessThanOrEqual(10, $tooSoon->json()['retry_after']);

        $this->backdateReroute($sessionId);
        self::assertSame(200, $this->reroute($sessionId)->status);
        self::assertSame(2, (int) NavigationSession::findForUser($sessionId, $userId)['reroute_count']);
    }

    public function testAStoppedCarsHeadingIsIgnored(): void
    {
        [, $sessionId] = $this->startedDrive();
        $before = count($this->fake->routeRequests);

        $this->reroute($sessionId, ['speed' => 0.5]);

        self::assertNull($this->fake->routeRequests[$before]->originHeading);
    }

    public function testRerouteUsesThePreferencesTheDriveStartedWith(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        RoutePreference::savePersonality($userId, 'easy');
        $before = count($this->fake->routeRequests);

        $this->reroute($sessionId);

        self::assertSame('fastest', $this->fake->routeRequests[$before]->personality);
    }

    public function testAFailedRerouteKeepsNothingAndSaysWhy(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        RoutingProviders::useForTesting(FakeRoutingProvider::down());

        $response = $this->reroute($sessionId);

        self::assertSame(503, $response->status);
        self::assertSame('unavailable', $response->json()['reason']);
        self::assertSame(0, (int) NavigationSession::findForUser($sessionId, $userId)['reroute_count']);
    }

    public function testRerouteChecksItsInput(): void
    {
        [, $sessionId] = $this->startedDrive();

        $response = $this->reroute($sessionId, ['lat' => 'north', 'heading' => 400, 'speed' => -1]);

        self::assertSame(422, $response->status);
        self::assertSame(['position', 'heading', 'speed'], array_keys($response->json()['errors']));
    }

    public function testEndingRecordsTheOutcomeAndDropsTheRoute(): void
    {
        [$userId, $sessionId] = $this->startedDrive();

        $response = $this->postJson("/api/navigation/{$sessionId}/end", ['status' => 'completed', 'distance_driven_m' => 53120], $this->headers());

        self::assertSame(200, $response->status, $response->body);
        self::assertSame(['id' => $sessionId, 'status' => 'completed', 'reroute_count' => 0, 'distance_driven_m' => 53120], $response->json()['session']);

        $session = NavigationSession::findForUser($sessionId, $userId);
        self::assertNotNull($session['ended_at']);
        self::assertNull($session['route_json']);

        // A retried end changes nothing; a reroute after the end is refused.
        $again = $this->postJson("/api/navigation/{$sessionId}/end", ['status' => 'abandoned', 'distance_driven_m' => 1], $this->headers());
        self::assertSame('completed', $again->json()['session']['status']);
        self::assertSame(53120, $again->json()['session']['distance_driven_m']);
        self::assertSame(409, $this->reroute($sessionId)->status);
    }

    public function testEndingChecksItsInput(): void
    {
        [, $sessionId] = $this->startedDrive();

        $response = $this->postJson("/api/navigation/{$sessionId}/end", ['status' => 'active', 'distance_driven_m' => -5], $this->headers());

        self::assertSame(422, $response->status);
        self::assertSame(['status', 'distance_driven_m'], array_keys($response->json()['errors']));
    }

    public function testAnotherUsersDriveIsNotFoundAnywhere(): void
    {
        [, $sessionId] = $this->startedDrive();
        $this->actingAs();

        self::assertSame(404, $this->reroute($sessionId)->status);
        self::assertSame(404, $this->postJson("/api/navigation/{$sessionId}/end", ['status' => 'abandoned'], $this->headers())->status);

        $page = $this->get("/navigate/{$sessionId}");
        self::assertSame(404, $page->status);
        self::assertStringContainsString('This drive wasn', $page->body);
        self::assertStringNotContainsString('Park City', $page->body);
    }

    public function testTheDrivingViewCannotLoadThe3dViewAndTheMapKnowsADriveIsOn(): void
    {
        [, $sessionId] = $this->startedDrive();

        $driving = $this->get("/navigate/{$sessionId}")->body;
        self::assertStringNotContainsString('cesium', strtolower($driving));
        self::assertStringNotContainsString('waypoint/map-3d', $driving);
        self::assertStringNotContainsString('data-view-toggle', $driving);
        // It reports moving / Passenger mode to the map screens through this module.
        self::assertStringContainsString('"/js/drive-state.js":"/js/drive-state.js?v=', $driving);

        // The map screen gets the active drive's id (only that: no position), so 3D can stay shut while moving.
        self::assertStringContainsString('data-drive="' . $sessionId . '"', $this->get('/map')->body);

        $this->postJson("/api/navigation/{$sessionId}/end", ['status' => 'abandoned'], $this->headers());
        self::assertStringContainsString('data-drive=""', $this->get('/map')->body);
    }

    public function testTheDrivingViewCarriesTheRouteAndItsControls(): void
    {
        [, $sessionId] = $this->startedDrive('rv');

        $page = $this->get("/navigate/{$sessionId}");

        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-nav-screen', $page->body);
        self::assertStringContainsString('To Park City', $page->body);
        self::assertStringContainsString('Clearance not guaranteed', $page->body, 'An RV drive shows the clearance notice.');
        self::assertStringContainsString('data-clearance-open', $page->body);
        self::assertStringContainsString('Drive east on Route 1.', html_entity_decode($page->body));
        foreach (['data-mute', 'data-overview', 'data-recenter', 'data-end-open', 'data-passenger', 'data-go'] as $control) {
            self::assertStringContainsString($control, $page->body);
        }
        self::assertStringNotContainsString('data-sim', $page->body, 'No simulator unless asked for.');
        // Road Battle's setup sheet (opens only when stopped or in Passenger mode) and its typed
        // callout box (Passenger mode, or development) are the only places with inputs.
        $outsideBattle = preg_replace(['#<form[^>]*data-battle-form.*?</form>#s', '#<form[^>]*data-rb-typed.*?</form>#s'], '', $page->body);
        self::assertStringNotContainsString('<input', (string) $outsideBattle, 'Nothing else to type into while driving.');
        self::assertMatchesRegularExpression('#<form[^>]*data-rb-typed[^>]*hidden#', $page->body, 'The typed box starts hidden.');
    }

    public function testACarDriveHasNoClearanceNotice(): void
    {
        [, $sessionId] = $this->startedDrive('car');

        self::assertStringNotContainsString('data-clearance-open', $this->get("/navigate/{$sessionId}")->body);
    }

    public function testAnEndedDriveSaysSoInsteadOfNavigating(): void
    {
        [, $sessionId] = $this->startedDrive();
        $this->postJson("/api/navigation/{$sessionId}/end", ['status' => 'completed', 'distance_driven_m' => 100], $this->headers());

        $page = $this->get("/navigate/{$sessionId}");

        self::assertSame(200, $page->status);
        self::assertStringContainsString('You arrived', $page->body);
        self::assertStringNotContainsString('data-nav-screen', $page->body);
    }

    public function testTheSimulatorIsOfferedOutsideProductionOnly(): void
    {
        [, $sessionId] = $this->startedDrive();

        self::assertStringContainsString('data-sim', $this->get("/navigate/{$sessionId}?simulate=1")->body);
        self::assertStringContainsString('data-simulate', $this->get('/map')->body);

        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';

        self::assertStringNotContainsString('data-sim', $this->get("/navigate/{$sessionId}?simulate=1")->body);
        self::assertStringNotContainsString('data-simulate', $this->get('/map')->body);
        self::assertStringContainsString('data-start', $this->get('/map')->body);
    }

    public function testMetricUsersGetMetricDirections(): void
    {
        $user = $this->actingAs();
        User::updateUnitSystem((int) $user['id'], 'metric');
        $vehicleId = $this->vehicle((int) $user['id']);
        $sessionId = (int) $this->startFromPlan($vehicleId, $this->plan($vehicleId)['options'][0])->json()['session']['id'];

        self::assertSame('metric', $this->fake->routeRequests[0]->unitSystem);
        self::assertSame('en-GB', $this->fake->routeRequests[0]->language);
        self::assertSame('metric', NavigationSession::preferences(NavigationSession::findForUser($sessionId, (int) $user['id']))['unit_system']);
    }
}
