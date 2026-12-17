<?php

declare(strict_types=1);

namespace Tests\Integration;

use Keel\App\Models\ProviderCache;
use Keel\App\Models\Vehicle;
use Keel\App\Services\LookAhead\LookAheadProviders;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Routing\RouteRequest;
use Keel\App\Services\Routing\ValhallaProvider;
use Keel\App\Services\Weather\NwsProvider;
use Keel\Core\Env;
use Tests\TestCase;

/**
 * The real National Weather Service, along a real Valhalla route from Salt Lake City to Park
 * City. Skips itself when either does not answer. Sends a User-Agent naming the test suite
 * and the app's URL; no personal contact goes out from tests.
 */
class NwsIntegrationTest extends TestCase
{
    private const SLC = ['lat' => 40.7608, 'lng' => -111.891];
    private const PARK_CITY = ['lat' => 40.6461, 'lng' => -111.498];
    private const USER_AGENT = 'Waypoint-tests/1.0 (integration suite)';

    protected function setUp(): void
    {
        parent::setUp();

        $valhalla = rtrim(trim((string) Env::get('VALHALLA_URL', '')), '/');

        if ($valhalla === '' || !$this->answers($valhalla . '/status', [])) {
            self::markTestSkipped("No Valhalla answering at '{$valhalla}/status'.");
        }

        if (!$this->answers('https://api.weather.gov/', ['User-Agent: ' . self::USER_AGENT])) {
            self::markTestSkipped('api.weather.gov does not answer from here.');
        }
    }

    private function route(): RouteLine
    {
        $request = RouteRequest::forVehicle(self::SLC, self::PARK_CITY, ['type' => 'car', 'height_m' => 1.5, 'width_m' => 1.8, 'length_m' => 4.5, 'weight_kg' => 1500], [], 'imperial');
        $route = ValhallaProvider::fromEnv()->route($request)[0];

        return RouteLine::fromRoute($route->toArray() + ['polyline_precision' => 6, 'duration_s' => $route->durationS]);
    }

    public function testHourlyDataIsReadAtTheHourEachPointIsReached(): void
    {
        $line = $this->route();
        $service = new LookAheadService(weather: new NwsProvider('https://api.weather.gov', self::USER_AGENT));
        $samples = $service->samples($line, 0.0, $line->total, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $report = (new NwsProvider('https://api.weather.gov', self::USER_AGENT, 3, 8))->forecast($samples, 'rv', 'imperial', microtime(true) + 20);

        self::assertTrue($report->available, 'NWS answered every request');
        self::assertGreaterThanOrEqual(4, count($samples), 'About every 10 miles on a 30-mile route, ends included');

        // Every sample's gridpoint has an hourly period covering the time the car gets there,
        // and later samples are reached later.
        $previous = 0;

        foreach ($samples as $sample) {
            $point = ProviderCache::get('nws:points:' . sprintf('%.2f,%.2f', $sample->lat, $sample->lng));
            self::assertNotNull($point);
            $forecast = ProviderCache::get('nws:forecast:' . $point['grid']);
            self::assertNotNull($forecast, "Forecast for {$point['grid']}");

            $eta = $sample->eta->getTimestamp();
            $hour = array_values(array_filter($forecast['hours'], static fn (array $h): bool => $h['start'] <= $eta && $eta < $h['end']));
            self::assertCount(1, $hour, 'Exactly one hourly period holds the ETA');
            self::assertSame(3600, $hour[0]['end'] - $hour[0]['start']);
            self::assertGreaterThanOrEqual($previous, $eta);
            $previous = $eta;

            fwrite(STDERR, sprintf("  %5.1f mi  %s  ETA %s  hour %s  %d%% %s\n", $sample->alongM / 1609.344, $point['grid'], gmdate('H:i', $eta), gmdate('H:i', $hour[0]['start']), $hour[0]['pop'], $hour[0]['short']));
        }
    }

    public function testATimeoutMeansWeatherUnavailableAndRoutingStillSucceeds(): void
    {
        // A non-routable address: the connection hangs until the 1-second timeout.
        LookAheadProviders::useForTesting(new NwsProvider('http://10.255.255.1', self::USER_AGENT, 1, 1));
        $user = $this->actingAs();
        Vehicle::create((int) $user['id'], ['name' => 'Car', 'type' => 'car', 'length_m' => 4.5, 'width_m' => 1.8, 'height_m' => 1.5, 'weight_kg' => 1500], true);

        $started = microtime(true);
        $response = $this->postJson('/api/routes', ['origin' => self::SLC, 'destination' => self::PARK_CITY + ['label' => 'Park City']], ['X-CSRF-Token' => $this->csrfToken()]);
        $elapsed = microtime(true) - $started;

        self::assertSame(200, $response->status, $response->body);
        $lookAhead = $response->json()['options'][0]['look_ahead'];
        self::assertFalse($lookAhead['weather']['available']);
        self::assertSame(['Some info unavailable'], $lookAhead['notes']);
        self::assertSame('Park City', end($lookAhead['items'])['title']);
        self::assertLessThan(10, $elapsed, 'One timeout per option, not one per request');
    }

    private function answers(string $url, array $headers): bool
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_HTTPHEADER => $headers, CURLOPT_NOBODY => true]);
        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        return $status >= 200 && $status < 500;
    }
}
