<?php

declare(strict_types=1);

namespace Tests\Support;

use Keel\App\Services\Places\PlaceSource;

/** Places held in memory, answered by box like the places table's spatial index. */
class FakePlaceSource implements PlaceSource
{
    public int $queries = 0;

    /** @var list<array> */
    private array $places = [];

    public function add(string $category, float $lat, float $lng, array $tags = [], ?string $name = null): self
    {
        $id = count($this->places) + 1;
        $this->places[] = [
            'id' => $id,
            'osm_type' => 'node',
            'osm_id' => 1000 + $id,
            'category' => $category,
            'name' => $name,
            'brand' => $tags['brand'] ?? null,
            'lat' => $lat,
            'lng' => $lng,
            'tags' => $tags + ($category === 'fuel' ? ['amenity' => 'fuel'] : []),
        ];

        return $this;
    }

    public function inBox(array $box, array $categories): array
    {
        $this->queries++;
        [$minLng, $minLat, $maxLng, $maxLat] = $box;

        return array_values(array_filter($this->places, static fn (array $place): bool => in_array($place['category'], $categories, true)
            && $place['lng'] >= $minLng && $place['lng'] <= $maxLng && $place['lat'] >= $minLat && $place['lat'] <= $maxLat));
    }
}
