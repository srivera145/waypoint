<?php

namespace Keel\App\Services\Traffic;

use Keel\App\Models\ProviderCache;
use Keel\App\Services\Http\HttpClient;
use Keel\Core\Env;

/**
 * TomTom's Traffic Incident Details API (v5): closures, accidents, road works and lane
 * closures in a bounding box. Needs TOMTOM_API_KEY; without one it is disabled, not broken.
 *
 * What TomTom's terms (read 2026-11-20, docs/look-ahead.md) shape here:
 * - Caching is allowed only for the client that asked, no longer than the response's own
 *   Cache-Control max-age, and never to serve other users. So the cache is per user, for
 *   the shorter of TOMTOM_CACHE_SECONDS (120) and max-age, and nothing is cached when the
 *   response sends no max-age.
 * - The licence excludes "Navigation Functionality" (turn-by-turn) without a separate
 *   agreement, so this provider is only used during a drive when TOMTOM_NAVIGATION_LICENSED
 *   is true. Route planning uses it either way.
 * - Results are never written anywhere else: no table of incidents, nothing derived.
 *
 * The boxes asked for are the route's, snapped outward to a 0.1 degree grid so a refresh a
 * few miles on asks for mostly the same boxes.
 *
 * Request-scoped deduplication, not caching: one provider object serves one Look Ahead request
 * (a plan with all its options, or one drive refresh) for one user. Within it each tile is
 * fetched once and its answer handed to every route option that needs it; the answer lives in
 * this object's memory only and goes when the request ends. Nothing extra reaches
 * provider_cache, and nothing is shared across requests or users. A failed tile is not asked
 * again within the request either.
 */
class TomTomProvider implements TrafficProvider
{
    public const NAME = 'tomtom';
    public const ATTRIBUTION = 'Traffic incidents © TomTom';

    /** TomTom's limit for one box. */
    public const MAX_BOX_KM2 = 10000.0;

    /** iconCategory => Waypoint's category. Only these four are asked for. */
    public const CATEGORIES = [
        1 => TrafficIncident::ACCIDENT,
        7 => TrafficIncident::LANE_RESTRICTION,
        8 => TrafficIncident::CLOSURE,
        9 => TrafficIncident::CONSTRUCTION,
    ];

    private const FIELDS = '{incidents{type,geometry{type,coordinates},properties{id,iconCategory,magnitudeOfDelay,events{description,code,iconCategory},from,to,delay,roadNumbers}}}';
    private const GRID_DEG = 0.1;

    private HttpClient $http;

    /** @var array<string, \Keel\App\Services\Http\HttpBatch> "user|language|tile" => its batch, while out */
    private array $pending = [];

    /** @var array<string, ?list<array>> "user|language|tile" => parsed incidents, or null when it failed; this request only */
    private array $answers = [];

    public function __construct(
        private string $apiKey,
        private string $baseUrl = 'https://api.tomtom.com',
        private float $connectTimeoutS = 2.0,
        private float $timeoutS = 4.0,
        private int $cacheSeconds = 120,
        private bool $navigationLicensed = false,
        ?HttpClient $http = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->http = $http ?? new HttpClient();
    }

    /** @param ?HttpClient $http shared with the weather provider, so both run at once */
    public static function fromEnv(?HttpClient $http = null): self
    {
        return new self(
            trim((string) Env::get('TOMTOM_API_KEY', '')),
            trim((string) Env::get('TOMTOM_URL', 'https://api.tomtom.com')) ?: 'https://api.tomtom.com',
            max(0.5, (float) Env::get('TOMTOM_CONNECT_TIMEOUT', 2)),
            max(0.5, (float) Env::get('TOMTOM_TIMEOUT', 4)),
            max(0, min(120, (int) Env::get('TOMTOM_CACHE_SECONDS', 120))),
            Env::get('TOMTOM_NAVIGATION_LICENSED', false) === true,
            $http,
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function enabled(): bool
    {
        return $this->apiKey !== '';
    }

    public function allowedInNavigation(): bool
    {
        return $this->navigationLicensed;
    }

    public function prefetch(array $boxes, int $userId, string $language, float $deadline): void
    {
        if (!$this->enabled()) {
            return;
        }

        $requests = [];

        foreach (self::tiles($boxes) as $tile) {
            $key = "{$userId}|{$language}|{$tile}";

            if (array_key_exists($key, $this->answers) || isset($this->pending[$key])) {
                continue;
            }

            // The per-user cache, within max-age (TomTom sends none today, so this is empty).
            $cached = ProviderCache::get("tomtom:{$language}:{$tile}", $userId);

            if ($cached !== null) {
                $this->answers[$key] = $cached;
                continue;
            }

            $requests[$key] = [
                'url' => $this->baseUrl . '/traffic/services/5/incidentDetails?' . http_build_query([
                    'key' => $this->apiKey,
                    'bbox' => $tile,
                    'fields' => self::FIELDS,
                    'language' => $language,
                    'categoryFilter' => implode(',', array_keys(self::CATEGORIES)),
                    'timeValidityFilter' => 'present',
                ], '', '&', PHP_QUERY_RFC3986),
                'headers' => ['Accept: application/json'],
            ];
        }

        if ($requests === []) {
            return;
        }

        $batch = $this->http->start($requests, $this->connectTimeoutS, min($this->timeoutS, $deadline - microtime(true)));

        foreach (array_keys($requests) as $key) {
            $this->pending[$key] = $batch;
        }
    }

    public function incidents(array $boxes, int $userId, string $language, float $deadline): TrafficReport
    {
        if (!$this->enabled()) {
            return TrafficReport::disabled();
        }

        $this->prefetch($boxes, $userId, $language, $deadline);
        $complete = true;
        $incidents = [];

        foreach (self::tiles($boxes) as $tile) {
            $key = "{$userId}|{$language}|{$tile}";

            if (isset($this->pending[$key])) {
                $this->receive($this->pending[$key], $userId, $language);
            }

            $list = $this->answers[$key] ?? null;

            if ($list === null) {
                $complete = false;
                continue;
            }

            foreach ($list as $data) {
                $incidents[$data['id']] ??= new TrafficIncident(
                    $data['id'],
                    $data['category'],
                    $data['description'],
                    $data['points'],
                    $data['delay_s'],
                    $data['road'],
                    'TomTom',
                    $data['cross_streets'] ?? [],
                );
            }
        }

        return new TrafficReport(true, $complete, array_values($incidents), self::ATTRIBUTION);
    }

    /** Waits for a batch and files each tile's answer for the rest of this request. */
    private function receive(\Keel\App\Services\Http\HttpBatch $batch, int $userId, string $language): void
    {
        foreach ($this->http->wait($batch) as $key => $response) {
            unset($this->pending[$key]);
            $tile = explode('|', (string) $key, 3)[2];
            $incidents = self::parse($response);
            $this->answers[$key] = $incidents;

            if ($incidents === null) {
                // The key never goes to the log.
                error_log(($response['sent'] ?? true)
                    ? sprintf('[Keel] Traffic: TomTom tile %s failed (status %d, %s).', $tile, $response['status'], $response['error'] ?: 'no error text')
                    : sprintf('[Keel] Traffic: TomTom tile %s not sent: the traffic time budget (TRAFFIC_TIMEOUT_MS) ran out first.', $tile));
                continue;
            }

            $ttl = min($this->cacheSeconds, self::maxAge($response['headers'] ?? []));
            ProviderCache::put("tomtom:{$language}:{$tile}", $incidents, $ttl, $userId);
        }
    }

    /**
     * The boxes snapped outward to the grid, merged where they snap to the same box, and
     * split when one is over TomTom's area limit.
     *
     * @return list<string> "minLng,minLat,maxLng,maxLat"
     */
    public static function tiles(array $boxes): array
    {
        $tiles = [];
        $snap = static fn (float $value, bool $up): float => ($up ? ceil($value / self::GRID_DEG) : floor($value / self::GRID_DEG)) * self::GRID_DEG;

        foreach ($boxes as [$minLng, $minLat, $maxLng, $maxLat]) {
            $box = [$snap($minLng, false), $snap($minLat, false), $snap($maxLng, true), $snap($maxLat, true)];

            foreach (self::split($box) as $piece) {
                $tiles[vsprintf('%.1F,%.1F,%.1F,%.1F', $piece)] = true;
            }
        }

        return array_keys($tiles);
    }

    private static function split(array $box): array
    {
        [$minLng, $minLat, $maxLng, $maxLat] = $box;
        $kmPerDeg = 111.32;
        $area = ($maxLng - $minLng) * $kmPerDeg * cos(deg2rad(($minLat + $maxLat) / 2)) * ($maxLat - $minLat) * $kmPerDeg;

        if ($area <= self::MAX_BOX_KM2) {
            return [$box];
        }

        $midLng = round(($minLng + $maxLng) / 2 / self::GRID_DEG) * self::GRID_DEG;
        $midLat = round(($minLat + $maxLat) / 2 / self::GRID_DEG) * self::GRID_DEG;

        return ($maxLng - $minLng) >= ($maxLat - $minLat)
            ? [...self::split([$minLng, $minLat, $midLng, $maxLat]), ...self::split([$midLng, $minLat, $maxLng, $maxLat])]
            : [...self::split([$minLng, $minLat, $maxLng, $midLat]), ...self::split([$minLng, $midLat, $maxLng, $maxLat])];
    }

    /**
     * The road an incident is on, and the cross streets where it starts and ends. TomTom writes
     * from/to as "cross street (road)": "UT-68/S Redwood Rd (W 200 S)" is W 200 S at Redwood
     * Rd. Without the brackets the road is roadNumbers, if any, and from/to are only the ends.
     *
     * @return array{0: ?string, 1: list<string>}
     */
    public static function where(array $properties): array
    {
        $road = null;
        $crossStreets = [];

        foreach (['from', 'to'] as $end) {
            $text = is_string($properties[$end] ?? null) ? trim($properties[$end]) : '';

            if ($text === '') {
                continue;
            }

            if (preg_match('/^(.*?)\s*\(([^()]+)\)$/u', $text, $match)) {
                $road ??= trim($match[2]);
                $text = trim($match[1]);
            }

            if ($text !== '') {
                $crossStreets[] = $text;
            }
        }

        $numbers = array_values(array_filter((array) ($properties['roadNumbers'] ?? []), 'is_string'));
        $road ??= $numbers !== [] ? implode(' / ', $numbers) : null;
        $crossStreets = array_values(array_unique(array_filter($crossStreets, static fn (string $street): bool => strcasecmp($street, (string) $road) !== 0)));

        return [$road !== null ? mb_substr($road, 0, 120) : null, array_map(static fn (string $street): string => mb_substr($street, 0, 120), $crossStreets)];
    }

    /** Seconds the response says it may be kept; 0 when it says nothing or forbids it. */
    public static function maxAge(array $headers): int
    {
        $control = strtolower((string) ($headers['cache-control'] ?? ''));

        if ($control === '' || str_contains($control, 'no-store') || str_contains($control, 'no-cache') || !preg_match('/max-age=(\d+)/', $control, $match)) {
            return 0;
        }

        return (int) $match[1];
    }

    /** @return ?list<array{id: string, category: string, description: string, points: list<array>, delay_s: ?int, road: ?string}> */
    public static function parse(array $response): ?array
    {
        if (($response['status'] ?? 0) !== 200 || !is_string($response['body'] ?? null)) {
            return null;
        }

        $data = json_decode($response['body'], true);

        if (!is_array($data) || !is_array($data['incidents'] ?? null)) {
            return null;
        }

        $incidents = [];

        foreach ($data['incidents'] as $feature) {
            $properties = $feature['properties'] ?? [];
            $category = self::CATEGORIES[(int) ($properties['iconCategory'] ?? 0)] ?? null;
            $geometry = $feature['geometry'] ?? [];
            $coordinates = ($geometry['type'] ?? null) === 'Point' ? [$geometry['coordinates'] ?? null] : ($geometry['coordinates'] ?? []);
            $points = [];

            foreach ((array) $coordinates as $pair) {
                if (is_array($pair) && is_numeric($pair[0] ?? null) && is_numeric($pair[1] ?? null)) {
                    $points[] = [(float) $pair[1], (float) $pair[0]];
                }
            }

            if ($category === null || $points === [] || !is_string($properties['id'] ?? null)) {
                continue;
            }

            $description = trim((string) ($properties['events'][0]['description'] ?? ''));
            $delay = $properties['delay'] ?? null;
            [$road, $crossStreets] = self::where($properties);

            $incidents[] = [
                'id' => 'tomtom:' . $properties['id'],
                'category' => $category,
                'description' => mb_substr($description, 0, 200),
                'points' => $points,
                // TomTom gives 0 for closures and for "no delay measured"; neither is a delay.
                'delay_s' => is_numeric($delay) && (int) $delay > 0 ? (int) $delay : null,
                'road' => $road,
                'cross_streets' => $crossStreets,
            ];
        }

        return $incidents;
    }
}
