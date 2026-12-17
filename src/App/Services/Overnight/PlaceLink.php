<?php

namespace Keel\App\Services\Overnight;

use Keel\App\Models\OvernightStop;
use Keel\App\Models\Place;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\LookAhead\TravelCenters;
use Keel\App\Services\Places\DatabasePlaceSource;
use Keel\App\Services\Places\PlaceSource;

/**
 * Links an overnight stop to the OpenStreetMap place it is, where one is close by and clearly
 * the same: within LINK_M, and of the same chain (TravelCenters), or sharing the brand or name.
 * A place already linked to another stop is left alone. No match, no link: the stop stands on
 * its own coordinates.
 */
class PlaceLink
{
    public const LINK_M = 150.0;

    private const CATEGORIES = [Place::TRUCK_STOP, Place::FUEL, Place::CAMPGROUND, Place::REST_AREA];

    public function __construct(private ?PlaceSource $places = null)
    {
    }

    /** @return array{place_id?: int, osm_ref?: string} */
    public function find(array $values, ?int $exceptStopId = null): array
    {
        if (!isset($values['lat'], $values['lng'])) {
            return [];
        }

        $this->places ??= new DatabasePlaceSource();
        $lat = (float) $values['lat'];
        $lng = (float) $values['lng'];
        $dLat = self::LINK_M / 111195;
        $dLng = $dLat / max(0.01, cos(deg2rad($lat)));
        $stopChain = TravelCenters::chain(['brand' => $values['brand'] ?? null, 'name' => $values['name'] ?? null]);
        $best = null;

        foreach ($this->places->inBox([$lng - $dLng, $lat - $dLat, $lng + $dLng, $lat + $dLat], self::CATEGORIES) as $place) {
            $distance = RouteLine::distance([$lat, $lng], [(float) $place['lat'], (float) $place['lng']]);

            if ($distance > self::LINK_M || !self::same($values, $stopChain, $place)) {
                continue;
            }

            if ($best === null || $distance < $best[0]) {
                $best = [$distance, $place];
            }
        }

        if ($best === null) {
            return [];
        }

        $osmRef = $best[1]['osm_type'] . ':' . $best[1]['osm_id'];
        $taken = OvernightStop::findByOsmRef($osmRef);

        if ($taken !== null && $taken['id'] !== $exceptStopId) {
            return [];
        }

        return ['place_id' => (int) $best[1]['id'], 'osm_ref' => $osmRef];
    }

    private static function same(array $values, ?array $stopChain, array $place): bool
    {
        $placeChain = TravelCenters::chain($place);

        if ($stopChain !== null || $placeChain !== null) {
            return $stopChain !== null && $placeChain !== null && $stopChain['label'] === $placeChain['label'];
        }

        foreach ([$values['brand'] ?? null, $values['name'] ?? null] as $ours) {
            foreach ([$place['brand'] ?? null, $place['name'] ?? null] as $theirs) {
                if ($ours !== null && $theirs !== null && $ours !== '' && $theirs !== ''
                    && (stripos($theirs, $ours) !== false || stripos($ours, $theirs) !== false)) {
                    return true;
                }
            }
        }

        return false;
    }
}
