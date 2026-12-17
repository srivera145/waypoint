<?php

namespace Keel\App\Services\LookAhead\Simulation;

use Keel\App\Models\Place;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Places\PlaceSource;

/**
 * Development only: the real places, with fuel hidden along an injected fuel gap and one
 * pretend fuel stop at its start, so the gap has a last stop to be announced at.
 */
class SimulatedPlaceSource implements PlaceSource
{
    /** Fuel this close to a point of the gap's stretch (points 1 km apart) is hidden: enough to
     * cover the 0.5 mi buffer between points (948 m at most), not enough to reach past its end. */
    private const HIDE_WITHIN_M = 1200.0;

    /** @param list<array> $injections LookAheadSimulation entries */
    public function __construct(private PlaceSource $inner, private array $injections)
    {
    }

    public function inBox(array $box, array $categories): array
    {
        $places = $this->inner->inBox($box, $categories);
        $gaps = array_values(array_filter($this->injections, static fn (array $injection): bool => $injection['kind'] === LookAheadSimulation::FUEL_GAP));

        if ($gaps === []) {
            return $places;
        }

        $places = array_values(array_filter($places, static function (array $place) use ($gaps): bool {
            if (!in_array($place['category'], [Place::FUEL, Place::TRUCK_STOP], true)) {
                return true;
            }

            foreach ($gaps as $gap) {
                foreach ($gap['stretch'] as $point) {
                    if (RouteLine::distance([(float) $place['lat'], (float) $place['lng']], $point) <= self::HIDE_WITHIN_M) {
                        return false;
                    }
                }
            }

            return true;
        }));

        [$minLng, $minLat, $maxLng, $maxLat] = $box;

        foreach ($gaps as $index => $gap) {
            [$lat, $lng] = $gap['stop'];

            if (in_array(Place::FUEL, $categories, true) && $lng >= $minLng && $lng <= $maxLng && $lat >= $minLat && $lat <= $maxLat) {
                $places[] = [
                    'id' => -1 - $index,
                    'osm_type' => 'node',
                    'osm_id' => -1 - $index,
                    'category' => Place::FUEL,
                    'name' => 'Simulated fuel stop',
                    'brand' => null,
                    'lat' => $lat,
                    'lng' => $lng,
                    'tags' => ['amenity' => 'fuel'],
                ];
            }
        }

        return $places;
    }
}
