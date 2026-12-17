<?php

namespace Keel\App\Services\LookAhead;

use Keel\App\Models\Place;
use Keel\App\Services\Places\DatabasePlaceSource;
use Keel\App\Services\Places\PlaceSource;

/**
 * Places along a stretch of route, and the stretches with no fuel.
 *
 * Candidates come from bounding boxes around short pieces of the route (one spatial query
 * each), then every candidate is measured against the line itself and kept only within its
 * category's buffer. Nothing is said about whether a place suits the vehicle here: that is
 * LookAheadService's wording, and it never goes past "likely".
 */
class CorridorService
{
    /** How far off the route each category may be, in metres. */
    public const BUFFERS_M = [
        Place::FUEL => 0.5 * RouteLine::METRES_PER_MILE,
        Place::TRUCK_STOP => 0.5 * RouteLine::METRES_PER_MILE,
        Place::FOOD => 0.5 * RouteLine::METRES_PER_MILE,
        Place::REST_AREA => 0.5 * RouteLine::METRES_PER_MILE,
        Place::DUMP_STATION => 0.5 * RouteLine::METRES_PER_MILE,
        Place::CAMPGROUND => 2.0 * RouteLine::METRES_PER_MILE,
        // A numbered exit is a node on the motorway itself (either carriageway).
        Place::JUNCTION => 150.0,
        // Found by the middle of its line, which may be a way off for a long one; LookAheadService
        // then measures the line itself against the route.
        Place::CONSTRUCTION => 3.0 * RouteLine::METRES_PER_MILE,
        // Road Battle: a landmark you can see, or at least is nearby.
        Place::LANDMARK => 5.0 * RouteLine::METRES_PER_MILE,
    ];

    /** A stretch at least this long with no fuel stop within the buffer is a fuel gap (60 mi). */
    public const FUEL_GAP_M = 60 * RouteLine::METRES_PER_MILE;

    /** Each spatial query covers this much route (5 mi). */
    private const PIECE_M = 8000.0;

    private PlaceSource $source;

    public function __construct(?PlaceSource $source = null)
    {
        $this->source = $source ?? new DatabasePlaceSource();
    }

    /**
     * Places within their category's buffer of the route between $fromM and $toM, nearest the
     * start first. $bufferM, when given, is the buffer for every category instead.
     *
     * @param list<string> $categories
     * @return list<array{place: array, along_m: float, offset_m: float}>
     */
    public function places(RouteLine $line, float $fromM, float $toM, array $categories, ?float $bufferM = null): array
    {
        $categories = array_values(array_intersect($categories, array_keys(self::BUFFERS_M)));

        if ($categories === [] || $toM <= $fromM) {
            return [];
        }

        $buffers = $bufferM === null ? self::BUFFERS_M : array_fill_keys(array_keys(self::BUFFERS_M), $bufferM);
        $padding = max(array_map(static fn (string $category): float => $buffers[$category], $categories));
        $seen = [];
        $found = [];

        foreach ($line->chunks($fromM, $toM, self::PIECE_M, $padding) as $chunk) {
            foreach ($this->source->inBox($chunk['box'], $categories) as $place) {
                $key = $place['osm_type'] . ':' . $place['osm_id'];

                if (isset($seen[$key])) {
                    continue;
                }

                $buffer = $buffers[$place['category']] ?? 0.0;
                // Measured over this piece and its neighbours, where its nearest point must be.
                $hit = $line->project((float) $place['lat'], (float) $place['lng'], max($fromM, $chunk['from_m'] - $padding * 2), min($toM, $chunk['to_m'] + $padding * 2), $buffer);

                if ($hit['offset_m'] <= $buffer) {
                    $seen[$key] = true;
                    $found[] = ['place' => $place, 'along_m' => $hit['along_m'], 'offset_m' => $hit['offset_m']];
                }
            }
        }

        usort($found, static fn (array $a, array $b): int => $a['along_m'] <=> $b['along_m'] ?: $a['offset_m'] <=> $b['offset_m']);

        return $found;
    }

    /** True for a place you can buy fuel at: fuel, or a truck stop tagged as a fuel station. */
    public static function sellsFuel(array $place): bool
    {
        return $place['category'] === Place::FUEL
            || ($place['category'] === Place::TRUCK_STOP && ($place['tags']['amenity'] ?? null) === 'fuel');
    }

    /**
     * Stretches of FUEL_GAP_M or more with no fuel stop, that begin between $fromM and $toM.
     *
     * $fuel is every fuel stop from $fromM to $searchedToM (places() with the fuel categories,
     * searched past $toM so a gap that starts inside the window can be measured to its end).
     * A gap begins at the last fuel stop before it, or at $fromM when there is none behind.
     * One that runs past $searchedToM, short of the route's end, is open: at least that long.
     *
     * @param list<array{place: array, along_m: float, offset_m: float}> $fuel
     * @return list<array{from_m: float, to_m: float, length_m: float, last_stop: ?array, to_destination: bool, open: bool}>
     */
    public static function fuelGaps(array $fuel, float $fromM, float $toM, float $searchedToM, float $routeTotalM): array
    {
        $stops = array_values(array_filter($fuel, static fn (array $hit): bool => self::sellsFuel($hit['place'])));
        $gaps = [];
        $previous = null;
        $previousAt = $fromM;

        foreach ($stops as $stop) {
            if ($stop['along_m'] - $previousAt >= self::FUEL_GAP_M && $previousAt <= $toM) {
                $gaps[] = self::gap($previousAt, $stop['along_m'], $previous, false, false);
            }

            $previous = $stop;
            $previousAt = $stop['along_m'];
        }

        $end = min($searchedToM, $routeTotalM);
        $toDestination = $searchedToM >= $routeTotalM;

        if ($end - $previousAt >= self::FUEL_GAP_M && $previousAt <= $toM) {
            $gaps[] = self::gap($previousAt, $end, $previous, $toDestination, !$toDestination);
        }

        return $gaps;
    }

    private static function gap(float $from, float $to, ?array $lastStop, bool $toDestination, bool $open): array
    {
        return [
            'from_m' => $from,
            'to_m' => $to,
            'length_m' => $to - $from,
            'last_stop' => $lastStop,
            'to_destination' => $toDestination,
            'open' => $open,
        ];
    }
}
