<?php

namespace Keel\App\Services\Geocoding;

use Keel\Core\Env;

/**
 * Searches a self-hosted Photon server (docker/photon). Its address, timeouts and result
 * language come from PHOTON_URL, PHOTON_CONNECT_TIMEOUT, PHOTON_TIMEOUT and PHOTON_LANGUAGE.
 *
 * Photon answers GeoJSON: one Feature per place, with the OSM tag and the address parts in
 * its properties. Those become a PlaceResult's two labels and its category.
 */
class PhotonProvider implements GeocodingProvider
{
    public const NAME = 'photon';

    /** Photon types that name an area: their county places them better than a town would. */
    private const AREA_TYPES = ['city', 'locality', 'district', 'county'];

    /** Photon types that are a street address, which read with a postcode. */
    private const ADDRESS_TYPES = ['house', 'street'];

    private string $baseUrl;

    /** @var \Closure(string $url, int $connectTimeoutS, int $timeoutS): array{status: int, body: ?string, error: string} */
    private \Closure $transport;

    /** True when requests go out over curl here (reverseMany() then runs several at once). */
    private bool $defaultTransport;

    /**
     * @param ?\Closure $transport sends one GET; tests pass a fake. Returns the HTTP status, the
     *        body (null when nothing came back) and a transport error ('' on success).
     */
    public function __construct(
        string $baseUrl,
        private int $connectTimeoutS = 2,
        private int $timeoutS = 5,
        private string $language = 'en',
        ?\Closure $transport = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->defaultTransport = $transport === null;
        $this->transport = $transport ?? $this->curl(...);
    }

    public static function fromEnv(): self
    {
        $url = trim((string) Env::get('PHOTON_URL', ''));

        if ($url === '') {
            error_log('[Keel] Geocoding: PHOTON_URL is not set.');
            throw GeocodingException::notConfigured();
        }

        return new self(
            $url,
            max(1, (int) Env::get('PHOTON_CONNECT_TIMEOUT', 2)),
            max(1, (int) Env::get('PHOTON_TIMEOUT', 5)),
            trim((string) Env::get('PHOTON_LANGUAGE', 'en')) ?: 'en',
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function search(string $query, ?float $nearLat, ?float $nearLng, int $limit): array
    {
        $parameters = ['q' => $query, 'limit' => max(1, $limit), 'lang' => $this->language];

        if ($nearLat !== null && $nearLng !== null) {
            $parameters += ['lat' => $nearLat, 'lon' => $nearLng];
        }

        $places = [];

        foreach ($this->features('/api', $parameters) as $feature) {
            $place = $this->placeFromFeature($feature);

            if ($place !== null) {
                $places[] = $place;
            }
        }

        return $places;
    }

    public function reverse(float $lat, float $lng): PlaceResult
    {
        foreach ($this->features('/reverse', ['lat' => $lat, 'lon' => $lng, 'limit' => 1, 'lang' => $this->language]) as $feature) {
            $place = $this->placeFromFeature($feature);

            if ($place !== null) {
                return $place;
            }
        }

        return PlaceResult::unnamed($lat, $lng);
    }

    /** One Photon Feature as a PlaceResult, or null when it has no usable point or name. */
    public function placeFromFeature(mixed $feature): ?PlaceResult
    {
        $coordinates = is_array($feature) ? ($feature['geometry']['coordinates'] ?? null) : null;
        $properties = is_array($feature) && is_array($feature['properties'] ?? null) ? $feature['properties'] : [];

        if (!is_array($coordinates) || !is_numeric($coordinates[0] ?? null) || !is_numeric($coordinates[1] ?? null)) {
            return null;
        }

        $lng = (float) $coordinates[0];
        $lat = (float) $coordinates[1];

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }

        $text = static fn (string $key): ?string => is_scalar($properties[$key] ?? null) && trim((string) $properties[$key]) !== ''
            ? trim((string) $properties[$key])
            : null;

        $type = $text('type');
        $street = $text('street');
        $number = $text('housenumber');
        $streetLine = $street === null ? null : trim(($number ?? '') . ' ' . $street);
        $town = $text('city') ?? $text('locality') ?? $text('district');
        $state = $text('state');
        $isUs = strtoupper((string) $text('countrycode')) === 'US';
        $county = $text('county');

        // OSM names most US counties bare ("Summit"); "Summit County" is how people say it.
        if ($county !== null && $isUs && !preg_match('/\b(County|Parish|Borough|Census Area|Municipality|City)$/i', $county)) {
            $county .= ' County';
        }

        $label = $text('name') ?? $streetLine ?? $town ?? $county ?? $state;
        // Before the postcode is added to it below.
        $stateName = $state;
        // A place that is itself a town has no city of its own in Photon: it is the town.
        $townName = $town ?? (in_array($type, ['city', 'locality'], true) ? $text('name') : null);

        if ($label === null) {
            return null;
        }

        if ($state !== null && in_array($type, self::ADDRESS_TYPES, true) && $text('postcode') !== null) {
            $state .= ' ' . $text('postcode');
        }

        $parts = [
            $label === $text('name') ? $streetLine : null,
            $town,
            $town === null || in_array($type, self::AREA_TYPES, true) ? $county : null,
            $state,
            $isUs ? null : $text('country'),
        ];

        $secondary = [];
        foreach ($parts as $part) {
            if ($part !== null && $part !== $label && !in_array($part, $secondary, true)) {
                $secondary[] = $part;
            }
        }

        $osmType = $text('osm_type');
        $osmId = $text('osm_id');

        return new PlaceResult(
            label: $label,
            secondaryLabel: $secondary === [] ? null : implode(', ', $secondary),
            lat: round($lat, 7),
            lng: round($lng, 7),
            category: PlaceCategory::fromOsm($text('osm_key'), $text('osm_value')),
            sourceRef: $osmType !== null && $osmId !== null ? 'osm:' . $osmType . $osmId : null,
            town: $townName,
            county: $county,
            state: $stateName,
            city: $text('city') ?? ($type === 'city' ? $text('name') : null),
        );
    }

    /** How many reverse lookups reverseMany() keeps in flight at once. */
    private const REVERSE_CONCURRENCY = 8;

    public function reverseMany(array $points): array
    {
        if ($points === []) {
            return [];
        }

        $urls = [];

        foreach ($points as $key => [$lat, $lng]) {
            $urls[$key] = $this->baseUrl . '/reverse?' . http_build_query(['lat' => round((float) $lat, 5), 'lon' => round((float) $lng, 5), 'limit' => 1, 'lang' => $this->language], '', '&', PHP_QUERY_RFC3986);
        }

        $bodies = $this->defaultTransport ? $this->getMany($urls) : array_map(fn (string $url): array => ($this->transport)($url, $this->connectTimeoutS, $this->timeoutS), $urls);
        $answers = [];
        $failed = 0;

        foreach ($points as $key => [$lat, $lng]) {
            $result = $bodies[$key] ?? ['status' => 0, 'body' => null, 'error' => 'not sent'];
            $decoded = is_string($result['body'] ?? null) && ($result['error'] ?? '') === '' && (int) ($result['status'] ?? 0) === 200 ? json_decode($result['body'], true) : null;

            if (!is_array($decoded) || !is_array($decoded['features'] ?? null)) {
                $failed++;
                $answers[$key] = null;
                continue;
            }

            $answers[$key] = PlaceResult::unnamed((float) $lat, (float) $lng);

            foreach ($decoded['features'] as $feature) {
                if (($place = $this->placeFromFeature($feature)) !== null) {
                    $answers[$key] = $place;
                    break;
                }
            }
        }

        if ($failed === count($points)) {
            $this->logFailure('Photon unreachable for reverse lookups', ['points' => count($points)]);
            throw GeocodingException::unavailable();
        }

        return $answers;
    }

    /** @return array<string|int, array{status: int, body: ?string, error: string}> */
    private function getMany(array $urls): array
    {
        $multi = curl_multi_init();
        $queue = $urls;
        $handles = [];
        $results = [];

        $add = function () use (&$queue, &$handles, $multi): void {
            while (count($handles) < self::REVERSE_CONCURRENCY && $queue !== []) {
                $key = array_key_first($queue);
                $handle = curl_init($queue[$key]);
                unset($queue[$key]);
                curl_setopt_array($handle, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => ['Accept: application/json'],
                    CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutS,
                    CURLOPT_TIMEOUT => $this->timeoutS,
                ]);
                curl_multi_add_handle($multi, $handle);
                $handles[(int) $handle] = [$key, $handle];
            }
        };

        $add();

        while ($handles !== []) {
            curl_multi_exec($multi, $running);

            while (($info = curl_multi_info_read($multi)) !== false) {
                [$key, $handle] = $handles[(int) $info['handle']];
                unset($handles[(int) $info['handle']]);
                $body = curl_multi_getcontent($handle);
                $results[$key] = [
                    'status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
                    'body' => $info['result'] === CURLE_OK && is_string($body) ? $body : null,
                    'error' => $info['result'] === CURLE_OK ? '' : curl_strerror($info['result']),
                ];
                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
                $add();
            }

            if ($handles !== []) {
                curl_multi_select($multi, 0.2);
            }
        }

        curl_multi_close($multi);

        return $results;
    }

    /** @return list<mixed> the response's features */
    private function features(string $path, array $parameters): array
    {
        $url = $this->baseUrl . $path . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $result = ($this->transport)($url, $this->connectTimeoutS, $this->timeoutS);
        $status = (int) ($result['status'] ?? 0);
        $raw = $result['body'] ?? null;

        if (!is_string($raw) || ($result['error'] ?? '') !== '') {
            $this->logFailure('Photon request failed', ['path' => $path, 'status' => $status, 'error' => $result['error'] ?? '']);
            throw GeocodingException::unavailable();
        }

        $decoded = json_decode($raw, true);

        if ($status !== 200 || !is_array($decoded) || !is_array($decoded['features'] ?? null)) {
            $this->logFailure('Photon returned an error', [
                'path' => $path,
                'status' => $status,
                'error' => is_array($decoded) ? ($decoded['message'] ?? null) : substr($raw, 0, 200),
            ]);
            throw GeocodingException::unavailable();
        }

        return array_values($decoded['features']);
    }

    /** @return array{status: int, body: ?string, error: string} */
    private function curl(string $url, int $connectTimeoutS, int $timeoutS): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutS,
            CURLOPT_TIMEOUT => $timeoutS,
        ]);

        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        return ['status' => $status, 'body' => is_string($response) ? $response : null, 'error' => $error];
    }

    private function logFailure(string $message, array $context): void
    {
        error_log('[Keel] Geocoding: ' . $message . ': ' . json_encode($context));
    }
}
