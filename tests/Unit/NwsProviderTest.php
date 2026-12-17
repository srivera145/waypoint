<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\Http\HttpClient;
use Keel\App\Services\Weather\NwsProvider;
use Keel\App\Services\Weather\WeatherSample;
use Tests\TestCase;

/**
 * The NWS provider against canned api.weather.gov answers (the shapes recorded live on
 * 2026-11-20). Extends the database TestCase because the provider caches in provider_cache.
 */
class NwsProviderTest extends TestCase
{
    /** @var list<string> every URL asked for */
    private array $requested = [];

    /** The hour the canned forecast starts, on the hour. */
    private int $base;

    private float $gustKmh = 72.42; // 45 mph
    private bool $down = false;
    private bool $alertsDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = intdiv(time(), 3600) * 3600;
        $this->requested = [];
    }

    private function provider(): NwsProvider
    {
        return new NwsProvider('https://api.weather.gov', 'Waypoint-test (tests@example.test)', 1, 2, new HttpClient(function (array $requests): array {
            return array_map(fn (array $request): array => $this->answer($request), $requests);
        }));
    }

    private function answer(array $request): array
    {
        $url = $request['url'];
        $this->requested[] = $url;
        self::assertContains('User-Agent: Waypoint-test (tests@example.test)', $request['headers']);

        if ($this->down || ($this->alertsDown && str_contains($url, '/alerts/'))) {
            return ['status' => 0, 'body' => null, 'error' => 'Operation timed out after 2000 milliseconds', 'headers' => []];
        }

        $iso = static fn (int $time): string => gmdate('Y-m-d\TH:i:sP', $time);

        if (preg_match('#/points/([-\d.]+),([-\d.]+)$#', $url, $match)) {
            // West of -111.7 is one gridpoint, east of it another.
            $east = (float) $match[2] > -111.7;
            $grid = $east ? '110,170' : '100,175';

            return $this->json(['properties' => [
                'gridId' => 'SLC',
                'gridX' => (int) explode(',', $grid)[0],
                'gridY' => (int) explode(',', $grid)[1],
                'forecastHourly' => "https://api.weather.gov/gridpoints/SLC/{$grid}/forecast/hourly",
                'forecastGridData' => "https://api.weather.gov/gridpoints/SLC/{$grid}",
                'forecastZone' => 'https://api.weather.gov/zones/forecast/' . ($east ? 'UTZ110' : 'UTZ105'),
                'county' => 'https://api.weather.gov/zones/county/UTC035',
                'timeZone' => 'America/Denver',
            ]]);
        }

        if (str_ends_with($url, '/forecast/hourly')) {
            $east = str_contains($url, '110,170');
            $periods = [];

            for ($h = 0; $h < 6; $h++) {
                // In the east, hour 2 brings heavy snow; everything else is dry.
                $wet = $east && $h === 2;
                $periods[] = [
                    'startTime' => $iso($this->base + $h * 3600),
                    'endTime' => $iso($this->base + ($h + 1) * 3600),
                    'probabilityOfPrecipitation' => ['unitCode' => 'wmoUnit:percent', 'value' => $wet ? 80 : 10],
                    'shortForecast' => $wet ? 'Heavy Snow' : 'Sunny',
                ];
            }

            return $this->json(['properties' => ['periods' => $periods]]);
        }

        if (preg_match('#/gridpoints/SLC/[\d,]+$#', $url)) {
            return $this->json(['properties' => [
                'windGust' => ['uom' => 'wmoUnit:km_h-1', 'values' => [['validTime' => $iso($this->base) . '/PT6H', 'value' => $this->gustKmh]]],
                'visibility' => ['uom' => 'wmoUnit:m', 'values' => [['validTime' => $iso($this->base) . '/PT6H', 'value' => 16000]]],
            ]]);
        }

        if (str_contains($url, '/alerts/active?zone=')) {
            return $this->json(['features' => [[
                'properties' => [
                    'id' => 'urn:oid:2.49.0.1.840.0.test',
                    'event' => 'Winter Storm Warning',
                    'severity' => 'Severe',
                    'status' => 'Actual',
                    'headline' => 'Winter Storm Warning until 5 PM MST',
                    'geocode' => ['UGC' => ['UTZ110']],
                ],
            ]]]);
        }

        return ['status' => 404, 'body' => '{}', 'error' => '', 'headers' => []];
    }

    private function json(array $data): array
    {
        return ['status' => 200, 'body' => json_encode($data), 'error' => '', 'headers' => []];
    }

    /** SLC to Park City: three samples, west to east, an hour apart starting half past. */
    private function samples(): array
    {
        $at = fn (int $minutes): \DateTimeImmutable => new \DateTimeImmutable('@' . ($this->base + $minutes * 60));

        return [
            new WeatherSample(0, 40.7608, -111.8910, $at(30)),
            new WeatherSample(16000, 40.7000, -111.6500, $at(90)),
            new WeatherSample(32000, 40.6461, -111.4980, $at(150)),
        ];
    }

    public function testTheForecastIsReadAtTheHourEachSampleIsReached(): void
    {
        $report = $this->provider()->forecast($this->samples(), 'car', 'imperial', microtime(true) + 5);
        $byType = [];

        foreach ($report->events as $event) {
            $byType[$event->type][] = $event;
        }

        self::assertTrue($report->available);
        // Only the last sample is reached during the snowy hour (base + 2 h).
        self::assertCount(1, $byType['precipitation']);
        $snow = $byType['precipitation'][0];
        self::assertSame('Heavy snow', $snow->title);
        self::assertSame(32000.0, $snow->alongM);
        self::assertSame('warning', $snow->severity);
        self::assertSame('Heavy snow expected', $snow->spoken);
        $local = (new \DateTimeImmutable('@' . ($this->base + 150 * 60)))->setTimezone(new \DateTimeZone('America/Denver'))->format('g A');
        self::assertStringContainsString("80% chance around {$local}", $snow->detail);

        // The middle sample is in the eastern gridpoint too, but reached an hour earlier: dry.
        self::assertCount(1, $byType['alert']);
        self::assertSame('Winter Storm Warning', $byType['alert'][0]->title);
        self::assertSame(16000.0, $byType['alert'][0]->alongM);
        self::assertSame('warning', $byType['alert'][0]->severity);
        self::assertArrayNotHasKey('wind', $byType);
    }

    public function testHighWindIsForLargeVehiclesOnlyAndFromFortyMph(): void
    {
        $rv = $this->provider()->forecast($this->samples(), 'rv', 'imperial', microtime(true) + 5);
        $car = $this->provider()->forecast($this->samples(), 'car', 'imperial', microtime(true) + 5);
        $wind = array_values(array_filter($rv->events, static fn ($event): bool => $event->type === 'wind'));

        // Both gridpoints are gusty, one after the other: one item, where it starts.
        self::assertCount(1, $wind);
        self::assertSame(0.0, $wind[0]->alongM);
        self::assertSame('High wind — high-profile vehicles', $wind[0]->title);
        self::assertStringContainsString('Gusts to 45 mph', $wind[0]->detail);
        self::assertSame([], array_filter($car->events, static fn ($event): bool => $event->type === 'wind'));

        // 38 mph is under the line, even for an RV. (A new gridpoint forecast: the cache is per gridpoint.)
        $this->setUp();
        $this->gustKmh = 61.2;
        $calm = $this->provider()->forecast($this->samples(), 'truck', 'imperial', microtime(true) + 5);
        self::assertSame([], array_filter($calm->events, static fn ($event): bool => $event->type === 'wind'));
    }

    public function testATimeoutMeansNoWeatherAndAFlagNotAnError(): void
    {
        $this->down = true;

        $report = $this->provider()->forecast($this->samples(), 'rv', 'imperial', microtime(true) + 5);

        self::assertTrue($report->enabled);
        self::assertFalse($report->available);
        self::assertSame([], $report->events);
    }

    public function testAPassedDeadlineAsksNothing(): void
    {
        $report = $this->provider()->forecast($this->samples(), 'car', 'imperial', microtime(true) - 1);

        self::assertFalse($report->available);
        self::assertSame([], $this->requested);
    }

    public function testAlertsFailingKeepsTheForecastButFlagsIt(): void
    {
        $this->alertsDown = true;

        $report = $this->provider()->forecast($this->samples(), 'car', 'imperial', microtime(true) + 5);

        self::assertFalse($report->available);
        self::assertSame(['precipitation'], array_values(array_unique(array_map(static fn ($event): string => $event->type, $report->events))));
    }

    public function testGridpointsForecastsAndAlertsAreCachedAndTheCacheKeysAreCoarse(): void
    {
        $this->provider()->forecast($this->samples(), 'car', 'imperial', microtime(true) + 5);
        $first = count($this->requested);
        $this->requested = [];
        $this->provider()->forecast($this->samples(), 'car', 'imperial', microtime(true) + 5);

        // 3 points, 2 hourly + 2 grid, 1 alerts; then nothing.
        self::assertSame(8, $first);
        self::assertSame([], $this->requested);

        // A point is asked for rounded to two decimals (about a kilometre), never exactly.
        $this->setUp();
        $this->provider()->forecast([new WeatherSample(0, 40.761234, -111.891234, new \DateTimeImmutable())], 'car', 'imperial', microtime(true) + 5);
        self::assertSame([], array_filter($this->requested, static fn (string $url): bool => str_contains($url, '40.761234')));
    }

    public function testConditionsAreWordedPlainly(): void
    {
        self::assertSame('Rain and snow', NwsProvider::condition('Chance Rain And Snow'));
        self::assertSame('Rain showers', NwsProvider::condition('Rain Showers Likely'));
        self::assertSame('Heavy rain', NwsProvider::condition('Heavy Rain'));
        self::assertSame('Snow', NwsProvider::condition('Slight Chance Snow then Sunny'));
        self::assertSame('notice', NwsProvider::alertSeverity('Wind Advisory', 'Moderate'));
        self::assertSame('info', NwsProvider::alertSeverity('Special Weather Statement', 'Minor'));
    }
}
