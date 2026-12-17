<?php

declare(strict_types=1);

namespace Tests\Feature;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\Place;
use Keel\App\Models\PlaceFact;
use Keel\App\Models\RestAreaCheck;
use Keel\App\Models\SpeechOutcome;
use Keel\App\Models\User;
use Keel\App\Models\Vehicle;
use Keel\App\Services\Geocoding\GeocodingProviders;
use Keel\App\Services\Geocoding\PlaceResult;
use Keel\App\Services\LookAhead\LookAheadProviders;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\App\Services\Trivia\FakeTriviaProvider;
use Keel\App\Services\Trivia\TriviaProviders;
use Keel\Core\Database;
use Tests\Support\FakeGeocodingProvider;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeRoutingProvider;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;
use Tests\Support\RestAreaFakes;
use Tests\TestCase;

/**
 * Discovery, rest areas for the direction of travel, and listening, through the app. The fake
 * route runs east from Salt Lake City to Park City in a straight line (about 22 miles); the fake
 * geocoder says it crosses from Utah into "Wyoming" halfway and enters Park City at 60%.
 */
class DiscoveryFeatureTest extends TestCase
{
    private const SLC = ['lat' => 40.7608, 'lng' => -111.891, 'label' => 'Salt Lake City'];
    private const PARK_CITY = ['lat' => 40.6461, 'lng' => -111.498, 'label' => 'Park City'];

    private FakeRoutingProvider $routing;
    private FakeTriviaProvider $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->routing = new FakeRoutingProvider();
        $this->routing->addRoute(2157, 53300, static fn (float $d): float => 1300.0, ['hasHighway' => true]);
        RoutingProviders::useForTesting($this->routing);
        $this->writer = new FakeTriviaProvider();
        TriviaProviders::useForTesting($this->writer);
        GeocodingProviders::useForTesting(new FakeGeocodingProvider([], null, static function (float $lat, float $lng): PlaceResult {
            $fraction = ($lng + 111.89) / 0.39;

            return new PlaceResult('a road', null, $lat, $lng, county: 'Summit County', state: $fraction < 0.5 ? 'Utah' : 'Wyoming', city: $fraction >= 0.6 ? 'Park City' : null);
        }));
        LookAheadProviders::useForTesting(new FakeWeatherProvider([]), new FakeTrafficProvider([]), new FakePlaceSource());
    }

    protected function tearDown(): void
    {
        $_ENV['FACTS_DAILY_LIMIT'] = $_SERVER['FACTS_DAILY_LIMIT'] = '120';
        parent::tearDown();
    }

    private static function along(float $fraction, float $northM = 0.0): array
    {
        return [40.76 + (40.65 - 40.76) * $fraction + $northM / 111195, -111.89 + 0.39 * $fraction];
    }

    private function headers(): array
    {
        return ['X-CSRF-Token' => $this->csrfToken()];
    }

    /** @return array{0: int, 1: int} user id, drive id */
    private function startedDrive(array $user = []): array
    {
        $user = $this->actingAs($user);
        $vehicleId = Vehicle::create((int) $user['id'], ['name' => 'Mine', 'type' => 'car', 'length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500], true);
        $plan = $this->postJson('/api/routes', [
            'origin' => ['lat' => self::SLC['lat'], 'lng' => self::SLC['lng']],
            'destination' => ['lat' => self::PARK_CITY['lat'], 'lng' => self::PARK_CITY['lng'], 'label' => 'Park City'],
            'vehicle_id' => $vehicleId,
        ], $this->headers())->json();
        $option = $plan['options'][0];
        $response = $this->postJson('/api/navigation/start', [
            'origin' => self::SLC, 'destination' => self::PARK_CITY, 'vehicle_id' => $vehicleId, 'label' => $option['label'], 'polyline' => $option['polyline'],
        ], $this->headers());
        self::assertSame(201, $response->status, $response->body);

        return [(int) $user['id'], (int) $response->json()['session']['id']];
    }

    public function testFactsAreMadeReadyOnceAndSharedThenServedFromProgressAlone(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        // Park City is entered a couple of minutes after the state line: at "regular" (a fact
        // every 10 minutes) there is time to say both before the end; at "occasional" there isn't.
        User::updateFunFacts($userId, 'regular');

        $prepared = $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers());
        self::assertSame(200, $prepared->status, $prepared->body);
        self::assertTrue($prepared->json()['ready']);
        self::assertSame(6, $prepared->json()['generated']);
        self::assertSame(['Wyoming', 'Park City'], $prepared->json()['places']);
        self::assertCount(1, $this->writer->factBriefs);

        // The plan is kept with the drive, for this route.
        $plan = json_decode((string) NavigationSession::findForUser($sessionId, $userId)['discovery_json'], true);
        self::assertSame(['state:wyoming', 'town:wyoming:park-city'], array_column($plan['triggers'], 'place_ref'));

        // Facts are shared: nothing more to write, this drive or another.
        self::assertSame(0, $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers())->json()['generated']);
        self::assertCount(1, $this->writer->factBriefs);

        $window = $this->getJson("/api/navigation/{$sessionId}/discovery?progress_m=0");
        self::assertSame(200, $window->status, $window->body);
        $triggers = array_column($window->json()['triggers'], null, 'kind');
        self::assertSame('Wyoming', $triggers['state']['name']);
        self::assertCount(3, $triggers['town']['facts']);
        self::assertSame('regular', $window->json()['frequency']);

        // Heard: never served to this user again.
        $heard = $triggers['town']['facts'][0]['id'];
        self::assertSame(200, $this->postJson("/api/facts/{$heard}/played", [], $this->headers())->status);
        $again = array_column($this->getJson("/api/navigation/{$sessionId}/discovery?progress_m=0")->json()['triggers'], null, 'kind');
        self::assertNotContains($heard, array_column($again['town']['facts'], 'id'));
        self::assertSame(1, PlaceFact::find($heard)['times_used']);
    }

    public function testAPlaceTheWriterLeftOutIsAskedAboutOnceMoreAtOnce(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        User::updateFunFacts($userId, 'regular');
        $lines = ['Wyoming was the first state to let women vote.', 'Yellowstone, the first national park, is mostly in Wyoming.', 'Devils Tower was the first national monument.'];
        $wyomingOnly = static fn (string $text): string => (string) json_encode(['facts' => array_map(static fn (string $line): array => ['place_ref' => 'state:wyoming', 'fact' => $line, 'category' => 'history', 'confidence' => 0.9, 'time_sensitive' => false, 'expires_at' => null], $lines)]);
        $this->writer->queueFacts($wyomingOnly('alpha'), $wyomingOnly('beta'), $wyomingOnly('gamma'));

        $first = $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers())->json();
        self::assertFalse($first['ready']);
        self::assertSame(['Park City'], $first['short']);

        // Next step: only Park City is asked about again; left out a second time, it waits.
        $second = $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers())->json();
        self::assertSame(['Park City'], array_column(array_map(static fn (array $place): array => $place, $this->writer->factBriefs[1]->places), 'name'));
        self::assertTrue($second['ready']);
        self::assertCount(2, $this->writer->factBriefs);
        self::assertTrue($this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers())->json()['ready']);
        self::assertCount(2, $this->writer->factBriefs);
    }

    public function testOnlyProgressIsAcceptedAndAnotherUsersDriveIsNotFound(): void
    {
        [, $sessionId] = $this->startedDrive();

        self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/discovery?progress_m=0&lat=40.7&lng=-111.8")->status);
        self::assertSame(422, $this->getJson("/api/navigation/{$sessionId}/discovery?progress_m=-5")->status);
        self::assertSame(422, $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 'here'], $this->headers())->status);

        $this->actingAs();
        self::assertSame(404, $this->getJson("/api/navigation/{$sessionId}/discovery?progress_m=0")->status);
        self::assertSame(404, $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers())->status);
    }

    public function testOffMeansNoFactsAndNothingWritten(): void
    {
        [$userId, $sessionId] = $this->startedDrive();
        User::updateFunFacts($userId, 'off');

        self::assertSame('off', $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers())->json()['reason']);
        self::assertSame([], $this->getJson("/api/navigation/{$sessionId}/discovery?progress_m=0")->json()['triggers']);
        self::assertSame([], $this->writer->factBriefs);
    }

    public function testWritingFactsIsCappedPerDay(): void
    {
        $_ENV['FACTS_DAILY_LIMIT'] = $_SERVER['FACTS_DAILY_LIMIT'] = '2';
        [, $sessionId] = $this->startedDrive();

        $prepared = $this->postJson("/api/navigation/{$sessionId}/discovery/prepare", ['progress_m' => 0], $this->headers())->json();

        self::assertSame('capped', $prepared['reason']);
        self::assertSame([], $this->writer->factBriefs);
    }

    public function testThatsWrongFlagsOncePerUserAndThreeUsersRetireTheFact(): void
    {
        $id = PlaceFact::create(['place_ref' => 'town:utah:park-city', 'region_key' => 'utah:summit-county', 'place_name' => 'Park City', 'category' => 'history', 'fact' => 'Park City began as a silver mining camp.', 'confidence' => 0.95, 'time_sensitive' => false, 'expires_at' => null, 'model' => 'fake']);

        $this->actingAs();
        $first = $this->postJson("/api/facts/{$id}/flag", [], $this->headers())->json();
        self::assertTrue($first['counted']);
        self::assertFalse($first['retired']);
        self::assertSame('Thanks, I\'ve flagged that fact for review.', $first['message']);
        self::assertFalse($this->postJson("/api/facts/{$id}/flag", [], $this->headers())->json()['counted']);
        self::assertSame(1, PlaceFact::find($id)['flag_count']);

        $this->actingAs();
        $this->postJson("/api/facts/{$id}/flag", [], $this->headers());
        $this->actingAs();
        $third = $this->postJson("/api/facts/{$id}/flag", [], $this->headers())->json();

        self::assertTrue($third['retired']);
        self::assertSame(PlaceFact::RETIRED, PlaceFact::find($id)['status']);
        self::assertSame([], PlaceFact::sayable(['town:utah:park-city']));
        self::assertSame(404, $this->postJson('/api/facts/999999/flag', [], $this->headers())->status);
    }

    public function testAdminsReviewEditRetireAndReactivateFacts(): void
    {
        $id = PlaceFact::create(['place_ref' => 'state:texas', 'region_key' => 'texas', 'place_name' => 'Texas', 'category' => 'history', 'fact' => 'Texas was an independent republic for nearly ten years.', 'confidence' => 0.95, 'time_sensitive' => false, 'expires_at' => null, 'model' => 'fake']);
        PlaceFact::flag($id, (int) $this->createUser()['id']);

        $this->actingAs();
        self::assertSame(302, $this->get('/admin/facts')->status);

        $this->actingAs(['is_super_admin' => 1]);
        $page = $this->get('/admin/facts?filter=flagged');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-fact="' . $id . '"', $page->body);
        self::assertStringContainsString('1 flag', $page->body);

        $tooLong = str_repeat('word ', 41);
        self::assertSame(422, $this->post("/admin/facts/{$id}/update", ['fact' => $tooLong, 'category' => 'history', '_csrf' => $this->csrfToken()])->status);
        self::assertSame(422, $this->post("/admin/facts/{$id}/update", ['fact' => 'Fine.', 'category' => 'history', 'time_sensitive' => '1', 'expires_at' => '2020-01-01', '_csrf' => $this->csrfToken()])->status);

        self::assertSame(302, $this->post("/admin/facts/{$id}/update", ['fact' => 'Texas was its own country from 1836 to 1845', 'category' => 'history', '_csrf' => $this->csrfToken()])->status);
        self::assertSame('Texas was its own country from 1836 to 1845.', PlaceFact::find($id)['fact']);

        $this->post("/admin/facts/{$id}/retire", ['_csrf' => $this->csrfToken()]);
        self::assertSame(PlaceFact::RETIRED, PlaceFact::find($id)['status']);
        $this->post("/admin/facts/{$id}/reactivate", ['_csrf' => $this->csrfToken()]);
        self::assertSame(PlaceFact::ACTIVE, PlaceFact::find($id)['status']);
        self::assertSame(0, PlaceFact::find($id)['flag_count']);
        self::assertSame(404, $this->get('/admin/facts/999999/edit')->status);
    }

    public function testFunFactsAndTheListeningWindowAreSettingsTheDrivingViewAndGameKnow(): void
    {
        [$userId, $sessionId] = $this->startedDrive();

        self::assertStringContainsString('&quot;fun_facts&quot;:&quot;occasional&quot;', $this->get("/navigate/{$sessionId}")->body);
        self::assertStringContainsString('&quot;listen_seconds&quot;:12', $this->get("/navigate/{$sessionId}")->body);

        self::assertSame(302, $this->post('/settings/fun-facts', ['fun_facts' => 'regular', '_csrf' => $this->csrfToken()])->status);
        self::assertSame(302, $this->post('/settings/listening', ['listen_seconds' => '16', '_csrf' => $this->csrfToken()])->status);
        self::assertSame(422, $this->post('/settings/fun-facts', ['fun_facts' => 'always', '_csrf' => $this->csrfToken()])->status);
        self::assertSame(422, $this->post('/settings/listening', ['listen_seconds' => '30', '_csrf' => $this->csrfToken()])->status);

        self::assertSame('regular', User::funFacts(User::find($userId)));
        $view = $this->get("/navigate/{$sessionId}")->body;
        self::assertStringContainsString('&quot;fun_facts&quot;:&quot;regular&quot;', $view);
        self::assertStringContainsString('&quot;listen_seconds&quot;:16', $view);
        self::assertStringContainsString('aria-pressed="true">16 seconds', $this->get('/vehicles')->body);
    }

    public function testSpeechOutcomesAreCountsOnly(): void
    {
        $this->actingAs();

        $response = $this->postJson('/api/speech/outcomes', [
            'platform' => 'app',
            'microphone' => 'bluetooth',
            'counts' => [['context' => 'game', 'outcome' => 'heard', 'count' => 3], ['context' => 'game', 'outcome' => 'low_confidence', 'count' => 1]],
        ], $this->headers());
        self::assertSame(200, $response->status, $response->body);
        $this->postJson('/api/speech/outcomes', ['platform' => 'app', 'microphone' => 'bluetooth', 'counts' => [['context' => 'game', 'outcome' => 'heard', 'count' => 2]]], $this->headers());

        $rows = array_column(SpeechOutcome::since(gmdate('Y-m-d')), 'count', 'outcome');
        self::assertSame(['heard' => 5, 'low_confidence' => 1], $rows);

        // Words are never taken, nor anything unknown.
        self::assertSame(422, $this->postJson('/api/speech/outcomes', ['platform' => 'app', 'microphone' => 'phone', 'counts' => [['context' => 'game', 'outcome' => 'heard', 'count' => 1, 'text' => 'Sam Denver']]], $this->headers())->status);
        self::assertSame(422, $this->postJson('/api/speech/outcomes', ['platform' => 'app', 'microphone' => 'phone', 'counts' => [['context' => 'game', 'outcome' => 'misheard', 'count' => 1]]], $this->headers())->status);
        self::assertSame(422, $this->postJson('/api/speech/outcomes', ['platform' => 'tv', 'microphone' => 'phone', 'counts' => []], $this->headers())->status);
        self::assertSame(['day', 'context', 'outcome', 'platform', 'microphone', 'count'], array_values(array_map(static fn (array $c): string => $c['Field'], Database::connection()->query('SHOW COLUMNS FROM speech_outcomes')->fetchAll(\PDO::FETCH_ASSOC))));
    }

    public function testADrivesRestAreasAreCheckedOnceStoredWithTheRouteAndOnlyTheRightDirectionIsShown(): void
    {
        // Real rows: every check is recorded against its place.
        [$eastLat, $eastLng] = self::along(0.4, 150);
        [$westLat, $westLng] = self::along(0.42, -150);
        Place::upsertMany([
            ['osm_type' => 'way', 'osm_id' => 1, 'category' => 'rest_area', 'name' => 'Eastbound Rest Area', 'brand' => null, 'lat' => $eastLat, 'lng' => $eastLng, 'tags' => ['highway' => 'rest_area', 'toilets' => 'yes']],
            ['osm_type' => 'way', 'osm_id' => 2, 'category' => 'rest_area', 'name' => 'Westbound Rest Area', 'brand' => null, 'lat' => $westLat, 'lng' => $westLng, 'tags' => ['highway' => 'rest_area']],
        ]);
        LookAheadProviders::useForTesting(new FakeWeatherProvider([]), new FakeTrafficProvider([]), null);
        $this->routing->accessAnswer = static fn (array $request): array => $request['via']['lat'] > 40.7166 ? RestAreaFakes::straight($request) : RestAreaFakes::turningAround($request);
        [$userId, $sessionId] = $this->startedDrive();

        $look = $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=0");
        self::assertSame(200, $look->status, $look->body);
        $rest = array_values(array_filter($look->json()['items'], static fn (array $item): bool => $item['kind'] === 'rest_area'));

        self::assertCount(1, $rest);
        self::assertSame('Eastbound rest area', $rest[0]['title']);
        self::assertStringContainsString('Restrooms', $rest[0]['detail']);

        // Stored with the drive, keyed to its route, and every check recorded with why.
        $stored = json_decode((string) NavigationSession::findForUser($sessionId, $userId)['rest_areas_json'], true);
        self::assertSame(['serves' => 1, 'other_way' => 1, 'unknown' => 0], $stored['counts']);
        self::assertSame(['serves' => 1, 'other_way' => 1, 'unknown' => 0], RestAreaCheck::countsSince('2000-01-01 00:00:00'));

        $asked = count($this->routing->accessRequests);
        $this->getJson("/api/navigation/{$sessionId}/lookahead?progress_m=1000");
        self::assertCount($asked, $this->routing->accessRequests);
    }
}
