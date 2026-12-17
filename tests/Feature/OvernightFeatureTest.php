<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\OvernightStop;
use Keel\App\Models\Place;
use Keel\App\Models\User;
use Keel\App\Models\Vehicle;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\Core\Database;
use Tests\Support\FakeRoutingProvider;
use Tests\TestCase;

/**
 * Overnight through the app: the search from the driving view, choosing a stop, arriving,
 * the hookups question, and /admin/overnight with its CSV import. The fake route runs from Salt
 * Lake City to Park City in a straight line, about 33 miles in 36 minutes.
 */
class OvernightFeatureTest extends TestCase
{
    private const SLC = ['lat' => 40.7608, 'lng' => -111.891, 'label' => 'Salt Lake City'];
    private const PARK_CITY = ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City'];
    private const POSITION = ['lat' => 40.716123, 'lng' => -111.768456, 'heading' => 92.4, 'speed' => 26.8];

    private FakeRoutingProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeRoutingProvider();
        $this->fake->addRoute(2157, 53300, static fn (float $d): float => 1300 + min($d, 15000) * 0.06, ['hasHighway' => true]);
        RoutingProviders::useForTesting($this->fake);
    }

    /** A point on the fake route, $fraction of the way along, $northM metres off it. */
    private static function along(float $fraction, float $northM = 0.0): array
    {
        return [round(40.76 + (40.65 - 40.76) * $fraction + $northM / 111195, 7), round(-111.89 + (-111.50 + 111.89) * $fraction, 7)];
    }

    private function headers(): array
    {
        return ['X-CSRF-Token' => $this->csrfToken()];
    }

    /** Signs a new user in with an RV, starts a drive, and returns [user id, drive id]. */
    private function startedDrive(string $type = 'rv'): array
    {
        $user = $this->actingAs();
        $size = $type === 'rv'
            ? ['length_m' => 10.7, 'width_m' => 2.6, 'height_m' => 3.81, 'weight_kg' => 10000, 'axle_count' => 2, 'axle_load_kg' => 6500]
            : ['length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500];
        $vehicleId = Vehicle::create((int) $user['id'], ['name' => 'Mine', 'type' => $type] + $size, true);
        $plan = $this->postJson('/api/routes', [
            'origin' => ['lat' => self::SLC['lat'], 'lng' => self::SLC['lng']],
            'destination' => ['lat' => self::PARK_CITY['lat'], 'lng' => self::PARK_CITY['lng'], 'label' => 'Park City'],
            'vehicle_id' => $vehicleId,
        ], $this->headers());
        self::assertSame(200, $plan->status, $plan->body);
        $option = $plan->json()['options'][0];

        $start = $this->postJson('/api/navigation/start', [
            'origin' => self::SLC,
            'destination' => self::PARK_CITY,
            'vehicle_id' => $vehicleId,
            'label' => $option['label'],
            'polyline' => $option['polyline'],
        ], $this->headers());
        self::assertSame(201, $start->status, $start->body);

        return [(int) $user['id'], (int) $start->json()['session']['id']];
    }

    private static function stop(array $overrides = []): int
    {
        [$lat, $lng] = self::along(0.5, 300);

        return OvernightStop::create($overrides + [
            'name' => 'Halfway RV Park', 'brand' => null, 'lat' => $lat, 'lng' => $lng,
            'rv_hookups' => 'unknown', 'hookup_types' => [], 'reservable' => 'unknown', 'source' => 'Test',
        ]);
    }

    private static function campground(int $osmId, string $name, float $fraction, array $tags = ['tourism' => 'caravan_site']): void
    {
        [$lat, $lng] = self::along($fraction, 400);
        Place::upsertMany([['osm_type' => 'node', 'osm_id' => $osmId, 'category' => 'campground', 'name' => $name, 'brand' => null, 'lat' => $lat, 'lng' => $lng, 'tags' => $tags]]);
    }

    private function choose(int $sessionId, string $ref): \Tests\Support\TestResponse
    {
        return $this->postJson("/api/navigation/{$sessionId}/stop", ['ref' => $ref] + self::POSITION, $this->headers());
    }

    public function testTheSearchFindsPlacesAheadSoonestFirstFromTheProgressAlone(): void
    {
        [, $sessionId] = $this->startedDrive();
        $late = self::stop(['name' => 'Near Park City', 'lat' => self::along(0.8, 200)[0], 'lng' => self::along(0.8)[1], 'rv_hookups' => 'yes', 'hookup_types' => ['50A']]);
        $early = self::stop(['name' => 'Early Stop', 'lat' => self::along(0.2, 200)[0], 'lng' => self::along(0.2)[1]]);
        $retired = self::stop(['name' => 'Retired Stop']);
        OvernightStop::retire($retired);
        self::campground(5001, 'Canyon Campground', 0.5);

        $response = $this->getJson("/api/navigation/{$sessionId}/overnight?progress_m=0");

        self::assertSame(200, $response->status, $response->body);
        $results = $response->json()['results'];
        self::assertSame(['Early Stop', 'Canyon Campground', 'Near Park City'], array_column($results, 'name'));
        self::assertSame(["stop:{$early}", 'osm:node:5001', "stop:{$late}"], array_column($results, 'ref'));
        self::assertSame(['unknown', 'unknown', 'yes'], array_column($results, 'rv_hookups'));
        self::assertSame(2, $response->json()['range_h']);
        $times = array_column($results, 'time_s');
        $sorted = $times;
        sort($sorted);
        self::assertSame($sorted, $times);

        // Further along, the early one is behind.
        $later = $this->getJson("/api/navigation/{$sessionId}/overnight?progress_m=20000&range_h=1")->json()['results'];
        self::assertNotContains('Early Stop', array_column($later, 'name'));

        // Nothing but progress and range: never a position.
        self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/overnight?progress_m=0&lat=40.7&lng=-111.8")->status);
        self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/overnight?progress_m=0&range_h=9")->status);
        self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/overnight")->status);
    }

    public function testChoosingAPlaceRoutesThereWithTheVehicleAndReroutesKeepGoingThere(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        $stopId = self::stop(['name' => 'Halfway RV Park']);
        $stop = OvernightStop::find($stopId);

        $response = $this->choose($sessionId, "stop:{$stopId}");

        self::assertSame(200, $response->status, $response->body);
        self::assertSame(['ref' => "stop:{$stopId}", 'label' => 'Halfway RV Park', 'lat' => round($stop['lat'], 6), 'lng' => round($stop['lng'], 6), 'arrived' => false], $response->json()['stop']);
        $request = end($this->fake->routeRequests);
        self::assertEqualsWithDelta($stop['lat'], $request->destinationLat, 1e-6);
        self::assertEqualsWithDelta($stop['lng'], $request->destinationLng, 1e-6);
        self::assertEqualsWithDelta(self::POSITION['lat'], $request->originLat, 1e-6);
        self::assertSame('rv', $request->vehicleType, 'The vehicle\'s restrictions apply.');
        self::assertEqualsWithDelta(3.81, $request->heightM, 1e-6);

        $session = NavigationSession::findForUser($sessionId, $userId);
        self::assertTrue(NavigationSession::headingToStop($session));
        self::assertNull($session['last_reroute_at'] === null ? null : 'set', 'Choosing a stop is not a reroute.');

        // A reroute goes to the stop, not past it.
        $reroute = $this->postJson("/api/navigation/{$sessionId}/reroute", self::POSITION, $this->headers());
        self::assertSame(200, $reroute->status, $reroute->body);
        self::assertEqualsWithDelta($stop['lat'], end($this->fake->routeRequests)->destinationLat, 1e-6);

        // A reload offers the drive to the stop, and tells the page about it.
        $page = $this->get("/navigate/{$sessionId}");
        self::assertStringContainsString('<dt>Stop</dt><dd>Halfway RV Park <span class="text-muted">(on the way, for the night)</span></dd>', $page->body);
        self::assertStringContainsString('&quot;stop&quot;:{&quot;ref&quot;:&quot;stop:' . $stopId . '&quot;', $page->body);

        // Look Ahead's end of the route is the stop.
        $items = $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0&traffic=0")->json()['items'];
        self::assertSame('Halfway RV Park', end($items)['title']);

        // A campground from the places table can be the stop; anything else can't.
        self::campground(5002, 'Canyon Campground', 0.6);
        self::assertSame(200, $this->choose($sessionId, 'osm:node:5002')->status);
        self::assertSame(404, $this->choose($sessionId, 'osm:node:999')->status);
        OvernightStop::retire($stopId);
        self::assertSame(404, $this->choose($sessionId, "stop:{$stopId}")->status);
        self::assertSame(422, $this->postJson("/api/navigation/{$sessionId}/stop", ['ref' => 'osm:node:5002'], $this->headers())->status);
    }

    public function testArrivingPlansOnFromTheStopItselfAndRemovingTheStopGoesBackToTheDestination(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        $stopId = self::stop();
        $stop = OvernightStop::find($stopId);
        $this->choose($sessionId, "stop:{$stopId}");

        $arrived = $this->postJson("/api/navigation/{$sessionId}/stop/arrived", [], $this->headers());

        self::assertSame(200, $arrived->status, $arrived->body);
        self::assertTrue($arrived->json()['stop']['arrived']);
        self::assertNull($arrived->json()['answered']);
        $request = end($this->fake->routeRequests);
        self::assertEqualsWithDelta($stop['lat'], $request->originLat, 1e-6, 'From the stop: no position was sent.');
        self::assertEqualsWithDelta(self::PARK_CITY['lat'], $request->destinationLat, 1e-4);
        self::assertFalse(NavigationSession::headingToStop(NavigationSession::findForUser($sessionId, $userId)));
        self::assertSame(409, $this->postJson("/api/navigation/{$sessionId}/stop/arrived", [], $this->headers())->status);

        // The driving view, reloaded next morning, offers the way on.
        $page = $this->get("/navigate/{$sessionId}");
        self::assertStringNotContainsString('(on the way, for the night)', $page->body);
        self::assertStringContainsString('data-overnight-open', $page->body);

        // Another stop, then removing it: on to the destination from where the vehicle is.
        $this->choose($sessionId, "stop:{$stopId}");
        $clear = $this->postJson("/api/navigation/{$sessionId}/stop/clear", self::POSITION, $this->headers());
        self::assertSame(200, $clear->status, $clear->body);
        self::assertEqualsWithDelta(self::PARK_CITY['lat'], end($this->fake->routeRequests)->destinationLat, 1e-4);
        self::assertNull(NavigationSession::stop(NavigationSession::findForUser($sessionId, $userId)));
        self::assertSame(409, $this->postJson("/api/navigation/{$sessionId}/stop/clear", self::POSITION, $this->headers())->status);
    }

    public function testOneReportNeverChangesAStopButThreeMatchingReportsDo(): void
    {
        $stopId = self::stop();

        foreach ([1, 2, 3] as $driver) {
            [, $sessionId] = $this->startedDrive();
            $this->choose($sessionId, "stop:{$stopId}");

            if ($driver === 1) {
                $early = $this->postJson("/api/navigation/{$sessionId}/stop/report", ['has_hookups' => true], $this->headers());
                self::assertSame(409, $early->status, 'Only once arrived.');
            }

            $this->postJson("/api/navigation/{$sessionId}/stop/arrived", [], $this->headers());
            self::assertSame(422, $this->postJson("/api/navigation/{$sessionId}/stop/report", ['has_hookups' => 'yes'], $this->headers())->status);
            $report = $this->postJson("/api/navigation/{$sessionId}/stop/report", ['has_hookups' => true], $this->headers());
            self::assertSame(200, $report->status, $report->body);

            if ($driver === 1) {
                // The same driver saying it again is still one report.
                $this->postJson("/api/navigation/{$sessionId}/stop/report", ['has_hookups' => true], $this->headers());
                $this->postJson("/api/navigation/{$sessionId}/stop/report", ['has_hookups' => true], $this->headers());
            }

            $status = OvernightStop::find($stopId)['rv_hookups'];
            self::assertSame($driver < 3 ? 'unknown' : 'yes', $status, "After driver {$driver}.");
            self::assertSame($status, $report->json()['rv_hookups']);
        }

        $stop = OvernightStop::find($stopId);
        self::assertSame('reports', $stop['status_source']);
        self::assertNotNull($stop['last_verified_at']);
        self::assertSame(['yes' => 0, 'no' => 0], OvernightStop::pendingReports($stop), 'The count starts again.');
    }

    public function testReportsOnACampgroundMakeItAStopAndMixedReportsChangeNothing(): void
    {
        self::campground(5003, 'Canyon Campground', 0.5);
        $answers = [true, false, true, false];

        foreach ($answers as $answer) {
            [, $sessionId] = $this->startedDrive();
            $this->choose($sessionId, 'osm:node:5003');
            $this->postJson("/api/navigation/{$sessionId}/stop/arrived", [], $this->headers());
            self::assertSame(200, $this->postJson("/api/navigation/{$sessionId}/stop/report", ['has_hookups' => $answer], $this->headers())->status);
        }

        $stop = OvernightStop::findByOsmRef('node:5003');
        self::assertSame('Canyon Campground', $stop['name']);
        self::assertSame('OpenStreetMap', $stop['source']);
        self::assertNotNull($stop['place_id']);
        self::assertSame('unknown', $stop['rv_hookups'], 'Two and two: no agreement.');
        self::assertSame(['yes' => 2, 'no' => 2], OvernightStop::pendingReports($stop));
    }

    public function testAnotherUsersDriveIsNotFound(): void
    {
        [, $sessionId] = $this->startedDrive();
        $stopId = self::stop();
        $this->actingAs();

        self::assertSame(404, $this->getJson("/api/navigation/{$sessionId}/overnight?progress_m=0")->status);
        self::assertSame(404, $this->choose($sessionId, "stop:{$stopId}")->status);
        self::assertSame(404, $this->postJson("/api/navigation/{$sessionId}/stop/report", ['has_hookups' => true], $this->headers())->status);
    }

    public function testTheAdminAreaIsForSuperAdminsAndManagesStops(): void
    {
        $this->actingAs();
        $page = $this->get('/admin/overnight');
        self::assertSame(302, $page->status);
        self::assertSame('/dashboard', $page->headers['Location'] ?? null);
        self::assertSame(302, $this->post('/admin/overnight', ['_csrf' => $this->csrfToken(), 'name' => 'X'])->status);
        self::assertSame([], OvernightStop::search()['rows']);

        $this->actingAs(['is_super_admin' => 1]);
        self::assertSame(200, $this->get('/admin/overnight')->status);
        self::assertSame(200, $this->get('/admin/overnight/create')->status);

        $bad = $this->post('/admin/overnight', ['_csrf' => $this->csrfToken(), 'name' => 'Lot', 'lat' => '30.1', 'lng' => '-94.1', 'rv_hookups' => 'unknown', 'hookup_types' => ['50A'], 'source' => '']);
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('Hookup types can only be given when RV hookups is yes.', $bad->body);
        self::assertStringContainsString('Say where this came from', $bad->body);

        $good = $this->post('/admin/overnight', [
            '_csrf' => $this->csrfToken(), 'name' => 'Beaumont Test Stop', 'brand' => 'Love\'s', 'lat' => '30.08', 'lng' => '-94.13',
            'rv_hookups' => 'yes', 'hookup_types' => ['30A', '50A'], 'sites' => '5', 'reservable' => 'yes',
            'reservation_url' => 'https://example.test/book', 'source' => 'Called the store',
        ]);
        self::assertSame('/admin/overnight?status_message=created', $good->headers['Location'] ?? null);
        $stop = OvernightStop::search('Beaumont')['rows'][0];
        self::assertSame('yes', $stop['rv_hookups']);
        self::assertSame(['30A', '50A'], $stop['hookup_types']);
        self::assertSame('admin', $stop['status_source']);
        self::assertNotNull($stop['last_verified_at']);

        $list = $this->get('/admin/overnight');
        self::assertStringContainsString('Beaumont Test Stop', $list->body);
        self::assertStringContainsString('RV hookups: yes', $list->body);

        $edit = $this->post("/admin/overnight/{$stop['id']}/update", [
            '_csrf' => $this->csrfToken(), 'name' => 'Beaumont Test Stop', 'brand' => 'Love\'s', 'lat' => '30.08', 'lng' => '-94.13',
            'rv_hookups' => 'no', 'reservable' => 'no', 'source' => 'Visited',
        ]);
        self::assertSame('/admin/overnight?status_message=updated', $edit->headers['Location'] ?? null);
        self::assertSame('no', OvernightStop::find($stop['id'])['rv_hookups']);
        self::assertSame([], OvernightStop::find($stop['id'])['hookup_types']);

        $this->post("/admin/overnight/{$stop['id']}/retire", ['_csrf' => $this->csrfToken()]);
        self::assertNotNull(OvernightStop::find($stop['id'])['retired_at']);
        self::assertSame([], OvernightStop::search('Beaumont')['rows']);
        $this->post("/admin/overnight/{$stop['id']}/restore", ['_csrf' => $this->csrfToken()]);
        self::assertNull(OvernightStop::find($stop['id'])['retired_at']);

        Database::connection()->exec("UPDATE overnight_stops SET last_verified_at = '2026-01-01 00:00:00' WHERE id = {$stop['id']}");
        $this->post("/admin/overnight/{$stop['id']}/verify", ['_csrf' => $this->csrfToken()]);
        self::assertNotSame('2026-01-01 00:00:00', OvernightStop::find($stop['id'])['last_verified_at']);
        self::assertSame(404, $this->get('/admin/overnight/99999/edit')->status);
    }

    public function testTheCsvImportReportsBadRowsImportsTheRestAndMatchesOnASecondRun(): void
    {
        $this->actingAs(['is_super_admin' => 1]);
        $csv = implode("\n", [
            "\u{FEFF}Name,Brand,LAT,lng,rv_hookups,hookup_types,sites,reservable,reservation_url,source,notes,last_verified,colour",
            'Sample RV Stop A,Love\'s,30.0838,-94.1265,yes,30A;50A,6,yes,https://example.test/a,Called the store,,2026-12-10,red',
            'Sample RV Stop B,,30.2,-93.2,unknown,,,unknown,,Visited,"Lot behind the shop, gravel",,',
            'Bad Latitude,,130,-93.2,unknown,,,unknown,,Visited,,,',
            'Types Without Yes,,30.3,-93.3,unknown,50A,,unknown,,Visited,,,',
            'No Source,,30.4,-93.4,unknown,,,unknown,,,,,',
            'Sample RV Stop B,,30.2,-93.2,unknown,,,unknown,,Visited,,,',
            ',,,,,,,,,,,,',
        ]);

        $response = $this->post('/admin/overnight/import', ['_csrf' => $this->csrfToken(), 'csv_text' => $csv]);

        self::assertSame(200, $response->status, $response->body);
        self::assertStringContainsString('Added 2, updated 0, unchanged 0, 4 not imported.', $response->body);
        self::assertStringContainsString('Columns ignored: colour.', $response->body);
        foreach ([4, 5, 6, 7] as $row) {
            self::assertStringContainsString('data-rejected-row="' . $row . '"', $response->body);
        }
        self::assertStringContainsString('Repeats row 3', $response->body);
        self::assertStringContainsString('Give the latitude', $response->body);
        self::assertSame(2, OvernightStop::search()['total']);
        $a = OvernightStop::search('Stop A')['rows'][0];
        self::assertSame(['30A', '50A'], $a['hookup_types']);
        self::assertSame('2026-12-10 00:00:00', $a['last_verified_at']);
        self::assertSame('admin', $a['status_source']);
        self::assertSame('Lot behind the shop, gravel', OvernightStop::search('Stop B')['rows'][0]['notes']);

        // The same good rows again: matched, not added twice; a changed one is updated.
        $again = implode("\n", [
            'name,lat,lng,source,rv_hookups',
            'Sample RV Stop A,30.0838,-94.1265,Called the store,yes',
            'Sample RV Stop B,30.2001,-93.2,Visited,no',
        ]);
        $second = $this->post('/admin/overnight/import', ['_csrf' => $this->csrfToken(), 'csv_text' => $again]);
        self::assertStringContainsString('Added 0, updated 1, unchanged 1.', $second->body, 'Only the columns given count: A is as it was.');
        self::assertSame('Love\'s', OvernightStop::search('Stop A')['rows'][0]['brand']);
        self::assertSame(2, OvernightStop::search()['total']);
        self::assertSame('no', OvernightStop::search('Stop B')['rows'][0]['rv_hookups']);

        $missing = $this->post('/admin/overnight/import', ['_csrf' => $this->csrfToken(), 'csv_text' => "name,lat\nX,30"]);
        self::assertSame(422, $missing->status);
        self::assertStringContainsString('Missing: lng, source.', $missing->body);
    }

    public function testTheSampleCsvInTheDocsImportsAsItSays(): void
    {
        $this->actingAs(['is_super_admin' => 1]);
        $csv = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/samples/overnight-sample.csv');

        $response = $this->post('/admin/overnight/import', ['_csrf' => $this->csrfToken(), 'csv_text' => $csv]);

        self::assertStringContainsString('Added 2, updated 0, unchanged 0, 2 not imported.', $response->body);
        self::assertStringContainsString('data-rejected-row="4"', $response->body);
        self::assertStringContainsString('data-rejected-row="5"', $response->body);
    }

    public function testOvernightStopsCanBeAnnouncedWhenChosen(): void
    {
        $user = $this->actingAs();
        $this->post('/settings/spoken-categories', ['_csrf' => $this->csrfToken(), 'categories' => ['construction', 'overnight']]);

        self::assertSame(['construction', 'overnight'], User::spokenCategories(User::find((int) $user['id'])));
        self::assertStringContainsString('Overnight stops with confirmed RV hookups', $this->get('/vehicles')->body);
    }
}
