<?php

declare(strict_types=1);

namespace Tests\Support;

use Keel\App\Services\Geocoding\GeocodingException;
use Keel\App\Services\Geocoding\GeocodingProvider;
use Keel\App\Services\Geocoding\PlaceResult;

/** A geocoder that answers from a fixed list, records what it was asked, and can be made to fail. */
class FakeGeocodingProvider implements GeocodingProvider
{
    /** @var list<array{query: string, lat: ?float, lng: ?float, limit: int}> */
    public array $searches = [];

    /** @var list<array{lat: float, lng: float}> */
    public array $reverses = [];

    /**
     * @param list<PlaceResult> $places
     * @param ?\Closure(float $lat, float $lng): PlaceResult $reverseAt answers reverse() by position, when given
     */
    public function __construct(private array $places = [], private ?GeocodingException $failure = null, private ?\Closure $reverseAt = null)
    {
    }

    public static function down(): self
    {
        return new self([], GeocodingException::unavailable());
    }

    public function name(): string
    {
        return 'fake';
    }

    public function search(string $query, ?float $nearLat, ?float $nearLng, int $limit): array
    {
        $this->searches[] = ['query' => $query, 'lat' => $nearLat, 'lng' => $nearLng, 'limit' => $limit];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $matches = array_filter($this->places, static fn (PlaceResult $place): bool => stripos($place->label, $query) !== false);

        return array_slice(array_values($matches), 0, $limit);
    }

    public function reverse(float $lat, float $lng): PlaceResult
    {
        $this->reverses[] = ['lat' => $lat, 'lng' => $lng];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($this->reverseAt !== null) {
            return ($this->reverseAt)($lat, $lng);
        }

        return $this->places[0] ?? PlaceResult::unnamed($lat, $lng);
    }

    public function reverseMany(array $points): array
    {
        $answers = [];

        foreach ($points as $key => [$lat, $lng]) {
            $answers[$key] = $this->reverse((float) $lat, (float) $lng);
        }

        return $answers;
    }
}
