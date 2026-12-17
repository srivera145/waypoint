<?php

namespace Keel\App\Services\Places;

/** Where CorridorService gets candidate places: the places table, or a stand-in in tests. */
interface PlaceSource
{
    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $box [minLng, minLat, maxLng, maxLat]
     * @param list<string> $categories Place::CATEGORIES values
     * @return list<array{id: int, osm_type: string, osm_id: int, category: string, name: ?string, brand: ?string, lat: float, lng: float, tags: array}>
     */
    public function inBox(array $box, array $categories): array;
}
