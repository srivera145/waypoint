<?php

namespace Keel\App\Services\Trivia;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\Place;
use Keel\App\Services\Geocoding\GeocodingException;
use Keel\App\Services\Geocoding\GeocodingProvider;
use Keel\App\Services\Geocoding\GeocodingProviders;
use Keel\App\Services\Geocoding\PlaceResult;
use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadProviders;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Places\PlaceImporter;
use Keel\App\Services\Places\PlaceSource;

/**
 * Works out a game's LocationContext, always on the server and never from a browser's
 * position:
 *   during a drive, from how far along its current route the car is (progress_m): the point
 *   there is reverse geocoded, landmarks come from the places table along the next 30 miles,
 *   and the next town is the first different town found looking ahead every 5 miles;
 *   in a standalone game, from the town the user typed, geocoded here.
 */
class LocationContextBuilder
{
    /** How far ahead a drive looks for landmarks and the next town (30 mi). */
    public const AHEAD_M = 30 * RouteLine::METRES_PER_MILE;

    /** Where the next town is looked for: every 5 miles ahead. */
    public const TOWN_STEP_M = 5 * RouteLine::METRES_PER_MILE;

    /** Around a standalone game's town, landmarks within 15 miles. */
    public const PLACE_RADIUS_M = 15 * RouteLine::METRES_PER_MILE;

    public const MAX_LANDMARKS = 12;

    private ?GeocodingProvider $geocoder;
    private PlaceSource $places;

    public function __construct(?GeocodingProvider $geocoder = null, ?PlaceSource $places = null)
    {
        $this->geocoder = $geocoder;
        $this->places = $places ?? LookAheadProviders::places();
    }

    /** @param array $session a navigation_sessions row the user owns, with its route */
    public function forDrive(array $session, float $progressM): LocationContext
    {
        $route = NavigationSession::route($session);

        if ($route === null) {
            return new LocationContext(LocationContext::DRIVE, null, null, null);
        }

        $line = RouteLine::fromRoute($route);
        $progressM = max(0.0, min($line->total, $progressM));
        $here = $this->reverse($line->pointAt($progressM));

        $landmarks = [];
        $corridor = new CorridorService($this->places);

        foreach ($corridor->places($line, $progressM, $progressM + self::AHEAD_M, [Place::LANDMARK]) as $hit) {
            $place = $hit['place'];

            if (($place['name'] ?? '') === '') {
                continue;
            }

            $landmarks[] = [
                'ref' => 'osm:' . $place['osm_type'] . $place['osm_id'],
                'name' => (string) $place['name'],
                'kind' => PlaceImporter::landmarkKind((array) $place['tags']) ?? 'landmark',
                'ahead_m' => round($hit['along_m'] - $progressM),
            ];
        }

        // The nearest first; a few at most, so the question writer stays on what is close.
        $landmarks = array_slice(self::uniqueByName($landmarks), 0, self::MAX_LANDMARKS);

        $nextTown = null;

        for ($ahead = self::TOWN_STEP_M; $ahead <= self::AHEAD_M && $progressM + $ahead <= $line->total; $ahead += self::TOWN_STEP_M) {
            $town = $this->reverse($line->pointAt($progressM + $ahead))?->town;

            if ($town !== null && $town !== $here?->town) {
                $nextTown = ['name' => $town, 'ahead_m' => $ahead];
                break;
            }
        }

        return new LocationContext(
            LocationContext::DRIVE,
            $here?->town,
            $here?->county,
            $here?->state,
            $landmarks,
            $nextTown,
            self::roadAt($route, $line, $progressM),
        );
    }

    /**
     * A standalone game's place, from what the user typed ("Park City, Utah"). Null when no
     * town or county is found for it.
     *
     * @return ?array{label: string, context: LocationContext}
     */
    public function forPlace(string $query): ?array
    {
        try {
            $results = $this->geocoder()->search($query, null, null, 5);
        } catch (GeocodingException) {
            return null;
        }

        foreach ($results as $result) {
            if ($result->state === null || ($result->town === null && $result->county === null)) {
                continue;
            }

            $landmarks = [];
            $box = self::box($result->lat, $result->lng, self::PLACE_RADIUS_M);

            foreach ($this->places->inBox($box, [Place::LANDMARK]) as $place) {
                $distance = RouteLine::distance([$result->lat, $result->lng], [(float) $place['lat'], (float) $place['lng']]);

                if ($distance <= self::PLACE_RADIUS_M && ($place['name'] ?? '') !== '') {
                    $landmarks[] = [
                        'ref' => 'osm:' . $place['osm_type'] . $place['osm_id'],
                        'name' => (string) $place['name'],
                        'kind' => PlaceImporter::landmarkKind((array) $place['tags']) ?? 'landmark',
                        'ahead_m' => null,
                        'distance' => $distance,
                    ];
                }
            }

            usort($landmarks, static fn (array $a, array $b): int => $a['distance'] <=> $b['distance']);
            $landmarks = array_map(static function (array $landmark): array {
                unset($landmark['distance']);

                return $landmark;
            }, array_slice(self::uniqueByName($landmarks), 0, self::MAX_LANDMARKS));

            $town = $result->town ?? $result->label;
            $label = implode(', ', array_filter([$town, $result->state]));

            return [
                'label' => $label,
                'context' => new LocationContext(LocationContext::PLACE, $result->town ?? null, $result->county, $result->state, $landmarks),
            ];
        }

        return null;
    }

    private function geocoder(): GeocodingProvider
    {
        return $this->geocoder ??= GeocodingProviders::resolve();
    }

    /** @param array{0: float, 1: float} $point [lat, lng] */
    private function reverse(array $point): ?PlaceResult
    {
        try {
            return $this->geocoder()->reverse(round($point[0], 5), round($point[1], 5));
        } catch (GeocodingException) {
            return null;
        }
    }

    /** The name of the road at $progressM, from the maneuver whose stretch holds it. */
    private static function roadAt(array $route, RouteLine $line, float $progressM): array
    {
        $names = [];

        foreach ((array) ($route['maneuvers'] ?? []) as $maneuver) {
            $begin = (int) ($maneuver['begin_shape_index'] ?? 0);

            if (($line->along[min($begin, count($line->along) - 1)] ?? INF) > $progressM) {
                break;
            }

            $names = array_values(array_map('strval', (array) ($maneuver['street_names'] ?? [])));
        }

        return array_slice($names, 0, 2);
    }

    private static function uniqueByName(array $landmarks): array
    {
        $seen = [];

        return array_values(array_filter($landmarks, static function (array $landmark) use (&$seen): bool {
            $key = mb_strtolower($landmark['name'], 'UTF-8');

            if (isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        }));
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} [minLng, minLat, maxLng, maxLat] */
    private static function box(float $lat, float $lng, float $radiusM): array
    {
        $dLat = $radiusM / (RouteLine::EARTH_RADIUS_M * M_PI / 180);
        $dLng = $dLat / max(0.01, cos($lat * M_PI / 180));

        return [$lng - $dLng, $lat - $dLat, $lng + $dLng, $lat + $dLat];
    }
}
