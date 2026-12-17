<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\Http\HttpClient;
use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Traffic\TomTomProvider;
use Keel\App\Services\Traffic\TrafficIncident;
use Keel\App\Services\Weather\NwsProvider;
use Keel\Core\Database;
use Tests\Support\FakePlaceSource;
use Tests\TestCase;

/**
 * Weather and traffic really run side by side: the real providers and the real curl client,
 * against a fake NWS and a fake TomTom served on 127.0.0.1 (tests/Support/http-fixture-server.php).
 * Nothing leaves the machine.
 */
class LookAheadConcurrencyTest extends TestCase
{
    private const WEATHER_MS = 1500;
    private const TRAFFIC_MS = 1000;

    /** @var list<resource> */
    private array $servers = [];

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A gridpoint cached by another test would send NWS requests to the real service.
        Database::connection()->exec('DELETE FROM provider_cache');
        $_ENV['WEATHER_TIMEOUT_MS'] = (string) self::WEATHER_MS;
        $_ENV['TRAFFIC_TIMEOUT_MS'] = (string) self::TRAFFIC_MS;
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }

        foreach ($this->files as $file) {
            @unlink($file);
        }

        unset($_ENV['WEATHER_TIMEOUT_MS'], $_ENV['TRAFFIC_TIMEOUT_MS']);
        parent::tearDown();
    }

    /** Starts a fixture server; gives back its base URL and the file its requests are logged to. */
    private function server(string $mode): array
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $log = tempnam(sys_get_temp_dir(), 'fix');
        $out = tempnam(sys_get_temp_dir(), 'srv');
        $this->files[] = $log;
        $this->files[] = $out;

        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__) . '/Support/http-fixture-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $out, 'a'], 2 => ['file', $out, 'a']],
            $pipes,
            null,
            ['FIXTURE_MODE' => $mode, 'FIXTURE_LOG' => $log] + getenv(),
        );
        self::assertIsResource($process);
        $this->servers[] = $process;

        for ($tries = 0; $tries < 100; $tries++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if ($socket !== false) {
                fclose($socket);
                file_put_contents($log, '');

                return ["http://127.0.0.1:{$port}", $log];
            }

            usleep(50000);
        }

        self::fail("The {$mode} fixture server did not start.");
    }

    /** @return list<float> when each request reached the server */
    private static function arrivals(string $log): array
    {
        return array_map(static fn (string $line): float => (float) explode(' ', $line)[0], array_filter(explode("\n", (string) file_get_contents($log))));
    }

    private function build(string $nwsUrl, string $tomtomUrl): array
    {
        $http = new HttpClient();
        $weather = new NwsProvider($nwsUrl, 'Waypoint-test (tests@example.test)', 1, 4, $http);
        $traffic = new TomTomProvider('test-key', $tomtomUrl, 1, 4, 120, false, $http);
        $service = new LookAheadService(new CorridorService(new FakePlaceSource()), $weather, $traffic);
        // East along W 200 S in Salt Lake City, under the fixture's closure.
        $line = new RouteLine([[40.7650, -111.9500], [40.7650, -111.9100]]);
        $user = (int) $this->createUser()['id'];

        $started = microtime(true);
        $result = $service->build($line, 0.0, LookAheadServiceTest::context(['user_id' => $user]) + LookAheadService::deadlines());

        return [$result, microtime(true) - $started, $started];
    }

    public function testAHangingWeatherServiceCostsOnlyTheWeather(): void
    {
        [$nws, $nwsLog] = $this->server('hang');
        [$tomtom, $tomtomLog] = $this->server('tomtom');

        [$result, $elapsed, $started] = $this->build($nws, $tomtom);

        // The traffic request went out at the start, not after the weather gave up...
        $sent = self::arrivals($tomtomLog);
        self::assertCount(1, $sent);
        self::assertLessThan(0.5, $sent[0] - $started);
        self::assertNotEmpty(self::arrivals($nwsLog));

        // ...so its items are there, and the request waited only for the weather's own budget.
        self::assertTrue($result['traffic']['available']);
        self::assertSame(['Road closed', 'Road closed · W 200 S'], array_column(array_values(array_filter($result['items'], static fn (array $item): bool => $item['kind'] === TrafficIncident::CLOSURE)), 'title'));
        self::assertFalse($result['weather']['available']);
        self::assertSame(['Some info unavailable'], $result['notes']);
        self::assertGreaterThan(self::WEATHER_MS / 1000 - 0.1, $elapsed);
        self::assertLessThan(self::WEATHER_MS / 1000 + 0.8, $elapsed);
    }

    public function testAHangingTrafficServiceCostsOnlyTheTrafficAndOnlyItsOwnBudget(): void
    {
        [$nws] = $this->server('notfound');
        [$tomtom] = $this->server('hang');

        [$result, $elapsed] = $this->build($nws, $tomtom);

        self::assertFalse($result['traffic']['available']);
        self::assertTrue($result['weather']['available'], 'A 404 point is simply outside the NWS area');
        self::assertSame(['Some info unavailable'], $result['notes']);
        self::assertGreaterThan(self::TRAFFIC_MS / 1000 - 0.1, $elapsed);
        self::assertLessThan(self::TRAFFIC_MS / 1000 + 0.8, $elapsed);
    }
}
