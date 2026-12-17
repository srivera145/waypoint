<?php

namespace Keel\App\Services\Weather;

use Keel\App\Models\ProviderCache;
use Keel\App\Models\VehicleType;
use Keel\App\Services\Http\HttpClient;
use Keel\App\Services\Units;
use Keel\Core\Env;

/**
 * The US National Weather Service API (api.weather.gov): free, keyless, US only.
 *
 * Per sample point: /points gives its forecast gridpoint and zones (cached 30 days: they
 * never move). Per gridpoint: the hourly forecast (chance and kind of precipitation) and the
 * raw grid data (wind gusts and visibility), cached 30 minutes. Once for all the zones the
 * route touches: active alerts, cached 5 minutes. Each step's requests go out together.
 *
 * NWS asks every client to send a User-Agent naming the application and a contact
 * (NWS_CONTACT_EMAIL). Cache keys are gridpoints, zones and points rounded to about a
 * kilometre, never a whole route, so the shared cache says nothing about anyone's trip.
 */
class NwsProvider implements WeatherProvider
{
    public const NAME = 'nws';

    /** Rain, snow and the rest count from this chance up. */
    public const PRECIPITATION_MIN_PCT = 40;

    /** Gusts this strong (40 mph) get the high-wind item, for large vehicles only. */
    public const HIGH_WIND_GUST_KMH = 64.37376;

    /** Visibility under 1 mile is worth a notice; under a quarter mile, a warning. */
    public const LOW_VISIBILITY_M = 1609.344;
    public const VERY_LOW_VISIBILITY_M = 402.336;

    private const POINTS_TTL_S = 30 * 86400;
    private const FORECAST_TTL_S = 30 * 60;
    private const ALERTS_TTL_S = 5 * 60;

    /** Only this much forecast is kept per gridpoint. */
    private const HORIZON_S = 48 * 3600;

    private const PRECIPITATION = '/rain|snow|sleet|ice|freezing|thunder|shower|drizzle|flurr|wintry|hail|blizzard/i';
    private const SEVERE_PRECIPITATION = '/thunder|snow|sleet|ice|freezing|heavy|blizzard|hail/i';

    private string $baseUrl;
    private HttpClient $http;

    public function __construct(
        string $baseUrl,
        private string $userAgent,
        private float $connectTimeoutS = 2.0,
        private float $timeoutS = 4.0,
        ?HttpClient $http = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->http = $http ?? new HttpClient();
    }

    /** @param ?HttpClient $http shared with the traffic provider, so both run at once */
    public static function fromEnv(?HttpClient $http = null): self
    {
        $contact = trim((string) Env::get('NWS_CONTACT_EMAIL', ''));
        $site = trim((string) Env::get('APP_URL', ''));
        $details = implode(', ', array_filter([$site, $contact]));

        return new self(
            trim((string) Env::get('NWS_URL', 'https://api.weather.gov')) ?: 'https://api.weather.gov',
            'Waypoint/1.0' . ($details !== '' ? " ({$details})" : ''),
            max(0.5, (float) Env::get('NWS_CONNECT_TIMEOUT', 2)),
            max(0.5, (float) Env::get('NWS_TIMEOUT', 4)),
            $http,
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function forecast(array $samples, string $vehicleType, string $unitSystem, float $deadline): WeatherReport
    {
        if ($samples === []) {
            return new WeatherReport(true, true);
        }

        $complete = true;

        // 1. Each sample's gridpoint and zones.
        $points = [];
        $missing = [];

        foreach ($samples as $index => $sample) {
            $key = sprintf('%.2f,%.2f', $sample->lat, $sample->lng);
            $points[$index] = $key;
            $missing[$key] ??= ProviderCache::get('nws:points:' . $key) === null ? $key : null;
        }

        $missing = array_filter($missing);
        $fetched = $this->fetch(array_map(fn (string $key): string => "{$this->baseUrl}/points/{$key}", array_combine($missing, $missing)), $deadline);

        foreach ($missing as $key) {
            $response = $fetched[$key];

            if ($response['status'] === 404) {
                // Outside the NWS's area (another country, the sea): nothing to forecast.
                ProviderCache::put('nws:points:' . $key, ['none' => true], self::POINTS_TTL_S);
            } elseif (($point = self::parsePoint($response)) !== null) {
                ProviderCache::put('nws:points:' . $key, $point, self::POINTS_TTL_S);
            } else {
                $complete = false;
            }
        }

        $gridpoints = [];
        $sampleGrid = [];
        $zones = [];

        foreach ($points as $index => $key) {
            $point = ProviderCache::get('nws:points:' . $key);

            if ($point === null || !empty($point['none'])) {
                continue;
            }

            $grid = $point['grid'];
            $gridpoints[$grid] = $point;
            $sampleGrid[$index] = $grid;
            $zones = array_merge($zones, $point['zones']);
        }

        if ($sampleGrid === [] && !$complete) {
            return WeatherReport::unavailable();
        }

        // 2. Each gridpoint's forecast, and the alerts for every zone, together.
        $forecasts = [];
        $requests = [];

        foreach ($gridpoints as $grid => $point) {
            $cached = ProviderCache::get('nws:forecast:' . $grid);

            if ($cached !== null) {
                $forecasts[$grid] = $cached;
            } else {
                $requests["hourly|{$grid}"] = $point['hourly_url'];
                $requests["grid|{$grid}"] = $point['grid_url'];
            }
        }

        $zones = array_values(array_unique($zones));
        sort($zones);
        $alertsKey = 'nws:alerts:' . implode(',', $zones);
        $alerts = $zones === [] ? [] : ProviderCache::get($alertsKey);

        if ($alerts === null) {
            $requests['alerts'] = "{$this->baseUrl}/alerts/active?zone=" . implode(',', $zones);
        }

        $fetched = $this->fetch($requests, $deadline);

        foreach ($gridpoints as $grid => $point) {
            if (isset($forecasts[$grid])) {
                continue;
            }

            $hours = self::parseHourly($fetched["hourly|{$grid}"]);
            $series = self::parseGridData($fetched["grid|{$grid}"]);

            if ($hours === null) {
                $complete = false;
                continue;
            }

            if ($series === null) {
                // Gusts and visibility are missing; precipitation still stands.
                $complete = false;
                $series = ['gust_kmh' => [], 'visibility_m' => []];
            } else {
                ProviderCache::put('nws:forecast:' . $grid, ['hours' => $hours] + $series, self::FORECAST_TTL_S);
            }

            $forecasts[$grid] = ['hours' => $hours] + $series;
        }

        if ($alerts === null) {
            $alerts = self::parseAlerts($fetched['alerts']);

            if ($alerts === null) {
                $complete = false;
                $alerts = [];
            } else {
                ProviderCache::put($alertsKey, $alerts, self::ALERTS_TTL_S);
            }
        }

        if ($forecasts === [] && !$complete) {
            return WeatherReport::unavailable();
        }

        $events = $this->events($samples, $sampleGrid, $gridpoints, $forecasts, $alerts, VehicleType::isLarge($vehicleType), $unitSystem);

        return new WeatherReport(true, $complete, $events);
    }

    /**
     * Turns forecasts at each sample's ETA into events. A condition that holds over several
     * samples in a row is one event, placed at the first.
     *
     * @return list<WeatherEvent>
     */
    private function events(array $samples, array $sampleGrid, array $gridpoints, array $forecasts, array $alerts, bool $large, string $unitSystem): array
    {
        $events = [];
        $previous = [];

        foreach ($samples as $index => $sample) {
            $grid = $sampleGrid[$index] ?? null;
            $forecast = $grid !== null ? ($forecasts[$grid] ?? null) : null;
            $current = [];

            if ($forecast === null) {
                $previous = [];
                continue;
            }

            $timezone = self::timezone($gridpoints[$grid]['time_zone'] ?? null);
            $at = $sample->eta->getTimestamp();
            $around = 'around ' . $sample->eta->setTimezone($timezone)->format('g A');
            $hour = self::valueAt($forecast['hours'], $at);

            if ($hour !== null && $hour['pop'] >= self::PRECIPITATION_MIN_PCT && preg_match(self::PRECIPITATION, $hour['short'])) {
                $condition = self::condition($hour['short']);
                $current['precipitation:' . $condition] = new WeatherEvent(
                    id: "nws:precipitation:{$grid}:{$condition}",
                    type: 'precipitation',
                    title: $condition,
                    detail: "{$hour['pop']}% chance {$around}. Forecast: {$hour['short']}.",
                    severity: preg_match(self::SEVERE_PRECIPITATION, $hour['short']) ? 'warning' : 'notice',
                    lat: $sample->lat,
                    lng: $sample->lng,
                    alongM: $sample->alongM,
                    spoken: preg_match(self::SEVERE_PRECIPITATION, $hour['short']) ? "{$condition} expected" : null,
                );
            }

            $visibility = self::valueAt($forecast['visibility_m'] ?? [], $at);

            if ($visibility !== null && $visibility['value'] < self::LOW_VISIBILITY_M) {
                $veryLow = $visibility['value'] < self::VERY_LOW_VISIBILITY_M;
                $current['visibility:' . ($veryLow ? 'very' : 'low')] = new WeatherEvent(
                    id: "nws:visibility:{$grid}:" . ($veryLow ? 'very' : 'low'),
                    type: 'visibility',
                    title: $veryLow ? 'Very low visibility' : 'Low visibility',
                    detail: 'Visibility under ' . ($unitSystem === Units::METRIC ? ($veryLow ? '400 m' : '1.6 km') : ($veryLow ? 'a quarter mile' : '1 mile')) . " forecast {$around}.",
                    severity: $veryLow ? 'warning' : 'notice',
                    lat: $sample->lat,
                    lng: $sample->lng,
                    alongM: $sample->alongM,
                    spoken: $veryLow ? 'Very low visibility expected' : null,
                );
            }

            $gust = self::valueAt($forecast['gust_kmh'] ?? [], $at);

            if ($large && $gust !== null && $gust['value'] >= self::HIGH_WIND_GUST_KMH) {
                $speed = $unitSystem === Units::METRIC
                    ? (int) (round($gust['value'] / 5) * 5) . ' km/h'
                    : (int) (round($gust['value'] / 1.609344 / 5) * 5) . ' mph';
                $current['wind'] = new WeatherEvent(
                    id: "nws:wind:{$grid}",
                    type: 'wind',
                    title: 'High wind — high-profile vehicles',
                    detail: "Gusts to {$speed} forecast {$around}.",
                    severity: 'warning',
                    lat: $sample->lat,
                    lng: $sample->lng,
                    alongM: $sample->alongM,
                    spoken: 'High winds for high-profile vehicles expected',
                );
            }

            foreach ($current as $key => $event) {
                if (!isset($previous[$key])) {
                    $events[] = $event;
                }
            }

            $previous = $current;
        }

        // Alerts: placed at the first sample inside any zone they cover.
        foreach ($alerts as $alert) {
            foreach ($samples as $index => $sample) {
                $grid = $sampleGrid[$index] ?? null;
                $zones = $grid !== null ? $gridpoints[$grid]['zones'] : [];

                if (array_intersect($zones, $alert['zones']) === []) {
                    continue;
                }

                $severity = self::alertSeverity($alert['event'], $alert['severity']);
                $events[] = new WeatherEvent(
                    id: 'nws:alert:' . $alert['id'],
                    type: 'alert',
                    title: $alert['event'],
                    detail: $alert['headline'],
                    severity: $severity,
                    lat: $sample->lat,
                    lng: $sample->lng,
                    alongM: $sample->alongM,
                    spoken: $severity === 'warning' ? "{$alert['event']} ahead" : null,
                );
                break;
            }
        }

        return $events;
    }

    /** "Chance Rain And Snow" => "Rain and snow"; "Heavy Rain" => "Heavy rain". */
    public static function condition(string $short): string
    {
        $text = preg_replace('/^(slight chance|chance|areas of|patchy|isolated|scattered|periods of)\s+/i', '', trim($short)) ?? $short;
        $text = preg_replace('/\s+(likely|then.*)$/i', '', $text) ?? $text;
        $text = strtolower($text);

        return ucfirst($text === '' ? 'precipitation' : $text);
    }

    public static function alertSeverity(string $event, ?string $nwsSeverity): string
    {
        if (preg_match('/warning/i', $event) || in_array($nwsSeverity, ['Extreme', 'Severe'], true)) {
            return 'warning';
        }

        return preg_match('/watch|advisory/i', $event) ? 'notice' : 'info';
    }

    /** @param array{status: int, body: ?string, error: string} $response */
    public static function parsePoint(array $response): ?array
    {
        $data = self::json($response);
        $properties = $data['properties'] ?? null;

        if (!is_array($properties) || !isset($properties['gridId'], $properties['gridX'], $properties['gridY'], $properties['forecastHourly'], $properties['forecastGridData'])) {
            return null;
        }

        $zone = static fn (mixed $url): ?string => is_string($url) && preg_match('#/([A-Z]{2}[CZ]\d{3})$#', $url, $match) ? $match[1] : null;

        return [
            'grid' => "{$properties['gridId']}/{$properties['gridX']},{$properties['gridY']}",
            'hourly_url' => (string) $properties['forecastHourly'],
            'grid_url' => (string) $properties['forecastGridData'],
            'zones' => array_values(array_filter([$zone($properties['forecastZone'] ?? null), $zone($properties['county'] ?? null)])),
            'time_zone' => is_string($properties['timeZone'] ?? null) ? $properties['timeZone'] : null,
        ];
    }

    /** @return ?list<array{start: int, end: int, pop: int, short: string}> */
    public static function parseHourly(array $response): ?array
    {
        $periods = self::json($response)['properties']['periods'] ?? null;

        if (!is_array($periods)) {
            return null;
        }

        $hours = [];
        $horizon = time() + self::HORIZON_S;

        foreach ($periods as $period) {
            $start = strtotime((string) ($period['startTime'] ?? ''));
            $end = strtotime((string) ($period['endTime'] ?? ''));

            if ($start === false || $end === false || $start > $horizon) {
                continue;
            }

            $hours[] = [
                'start' => $start,
                'end' => $end,
                'pop' => (int) ($period['probabilityOfPrecipitation']['value'] ?? 0),
                'short' => trim((string) ($period['shortForecast'] ?? '')),
            ];
        }

        return $hours;
    }

    /** @return ?array{gust_kmh: list<array{start: int, end: int, value: float}>, visibility_m: list<array{start: int, end: int, value: float}>} */
    public static function parseGridData(array $response): ?array
    {
        $properties = self::json($response)['properties'] ?? null;

        if (!is_array($properties)) {
            return null;
        }

        return [
            'gust_kmh' => self::series($properties['windGust'] ?? null, ['wmoUnit:km_h-1' => 1.0, 'wmoUnit:m_s-1' => 3.6]),
            'visibility_m' => self::series($properties['visibility'] ?? null, ['wmoUnit:m' => 1.0, 'wmoUnit:km' => 1000.0]),
        ];
    }

    /** @return ?list<array{id: string, event: string, severity: ?string, headline: string, zones: list<string>}> */
    public static function parseAlerts(array $response): ?array
    {
        $features = self::json($response)['features'] ?? null;

        if (!is_array($features)) {
            return null;
        }

        $alerts = [];

        foreach ($features as $feature) {
            $properties = $feature['properties'] ?? [];
            $zones = $properties['geocode']['UGC'] ?? [];

            if (!is_string($properties['event'] ?? null) || !is_array($zones) || ($properties['status'] ?? 'Actual') !== 'Actual') {
                continue;
            }

            $alerts[] = [
                'id' => (string) ($properties['id'] ?? md5(json_encode($properties))),
                'event' => $properties['event'],
                'severity' => is_string($properties['severity'] ?? null) ? $properties['severity'] : null,
                'headline' => mb_substr(trim((string) ($properties['headline'] ?? $properties['event'])), 0, 300),
                'zones' => array_values(array_map('strval', $zones)),
            ];
        }

        return $alerts;
    }

    /** One NWS time series ({uom, values: [{validTime: "start/duration", value}]}) in one unit. */
    private static function series(mixed $layer, array $factors): array
    {
        if (!is_array($layer) || !is_array($layer['values'] ?? null)) {
            return [];
        }

        $factor = $factors[$layer['uom'] ?? ''] ?? null;

        if ($factor === null) {
            return [];
        }

        $series = [];
        $horizon = time() + self::HORIZON_S;

        foreach ($layer['values'] as $entry) {
            [$startText, $duration] = array_pad(explode('/', (string) ($entry['validTime'] ?? ''), 2), 2, 'PT1H');
            $start = strtotime($startText);

            if ($start === false || $start > $horizon || !is_numeric($entry['value'] ?? null)) {
                continue;
            }

            try {
                $end = (new \DateTimeImmutable('@' . $start))->add(new \DateInterval($duration))->getTimestamp();
            } catch (\Exception) {
                $end = $start + 3600;
            }

            $series[] = ['start' => $start, 'end' => $end, 'value' => (float) $entry['value'] * $factor];
        }

        return $series;
    }

    /** The entry of a start/end list that covers $at. */
    private static function valueAt(array $entries, int $at): ?array
    {
        foreach ($entries as $entry) {
            if ($entry['start'] <= $at && $at < $entry['end']) {
                return $entry;
            }
        }

        return null;
    }

    private static function timezone(?string $name): \DateTimeZone
    {
        try {
            return new \DateTimeZone($name ?? 'UTC');
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    private static function json(array $response): ?array
    {
        if (($response['status'] ?? 0) !== 200 || !is_string($response['body'] ?? null)) {
            return null;
        }

        $data = json_decode($response['body'], true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, string> $urls
     * @return array<string, array{status: int, body: ?string, error: string, headers: array}>
     */
    private function fetch(array $urls, float $deadline): array
    {
        if ($urls === []) {
            return [];
        }

        $remaining = $deadline - microtime(true);
        $responses = $this->http->getMany(
            array_map(fn (string $url): array => ['url' => $url, 'headers' => ['User-Agent: ' . $this->userAgent, 'Accept: application/geo+json']], $urls),
            $this->connectTimeoutS,
            min($this->timeoutS, $remaining),
        );

        foreach ($responses as $key => $response) {
            if (!($response['sent'] ?? true)) {
                error_log(sprintf('[Keel] Weather: NWS %s not sent: the weather time budget (WEATHER_TIMEOUT_MS) ran out first.', $key));
            } elseif ($response['status'] !== 200 && $response['status'] !== 404) {
                error_log(sprintf('[Keel] Weather: NWS %s failed (status %d, %s).', $key, $response['status'], $response['error'] ?: 'no error text'));
            }
        }

        return $responses;
    }
}
