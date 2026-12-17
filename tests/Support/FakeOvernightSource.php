<?php

declare(strict_types=1);

namespace Tests\Support;

use Keel\App\Services\Overnight\OvernightSource;

/** Overnight stops held in memory, answered by box like overnight_stops' lat/lng index. */
class FakeOvernightSource implements OvernightSource
{
    /** @var list<array> */
    private array $stops = [];

    public function add(float $lat, float $lng, array $overrides = []): self
    {
        $this->stops[] = $overrides + [
            'id' => count($this->stops) + 1,
            'place_id' => null,
            'osm_ref' => null,
            'brand' => null,
            'name' => 'Stop ' . (count($this->stops) + 1),
            'lat' => $lat,
            'lng' => $lng,
            'rv_hookups' => 'unknown',
            'hookup_types' => [],
            'sites' => null,
            'reservable' => 'unknown',
            'reservation_url' => null,
            'source' => 'Test',
            'status_source' => null,
            'notes' => null,
            'last_verified_at' => null,
            'retired_at' => null,
        ];

        return $this;
    }

    public function inBox(array $box): array
    {
        [$minLng, $minLat, $maxLng, $maxLat] = $box;

        return array_values(array_filter($this->stops, static fn (array $stop): bool => $stop['retired_at'] === null
            && $stop['lng'] >= $minLng && $stop['lng'] <= $maxLng && $stop['lat'] >= $minLat && $stop['lat'] <= $maxLat));
    }
}
