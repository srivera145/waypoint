<?php

namespace Keel\App\Services\Overnight;

use Keel\App\Models\OvernightStop;
use Keel\App\Models\Place;
use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadProviders;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\LookAhead\TravelCenters;

/**
 * "Find a place to stop for the night": overnight stops (overnight_stops) and campgrounds (the
 * places table) ahead on the route, within the next RANGE hours of driving and OFF_ROUTE_M of
 * the road, soonest first.
 *
 * Measured along the drive's own route from progress_m, as Look Ahead is: the browser sends no
 * position. Time to a place off the route adds a rough detour (DETOUR_FACTOR times the
 * straight line, at DETOUR_SPEED_MPS), so every time and distance is "about".
 *
 * RV hookups are only ever what the stop's row says: 'yes' or 'no' once an admin or three users
 * have confirmed it, otherwise 'unknown'. A campground from OpenStreetMap is always 'unknown'.
 *
 * Which places make the list (MAX_RESULTS): every stop with confirmed hookups, then one place per
 * stretch of the range (so a city's many campgrounds don't crowd out the evening ahead), then the
 * best of the rest. Better means, in order: confirmed hookups, another curated stop, a named
 * campground, an unnamed one (rank 0 to 3). The list itself is soonest first.
 */
class OvernightSearch
{
    public const RANGE_HOURS = [1, 2, 3, 4];
    public const DEFAULT_RANGE_H = 2;

    /** "A few miles off the route" (3 mi). */
    public const OFF_ROUTE_M = 3 * RouteLine::METRES_PER_MILE;

    public const MAX_RESULTS = 8;

    /** Road distance to a place off the route, against the straight line. */
    private const DETOUR_FACTOR = 1.4;

    /** Speed on the roads off the route (about 30 mph). */
    private const DETOUR_SPEED_MPS = 13.4;

    /** A campground this close to a stop with the same name, or linked to it, is that stop. */
    private const SAME_M = 150.0;

    /** Each spatial query covers this much route (5 mi), as Look Ahead's do. */
    private const PIECE_M = 8000.0;

    private const LABEL_MAX = 22;

    /** rank: how good a place is to suggest, best first. */
    public const RANK_CONFIRMED = 0;
    public const RANK_STOP = 1;
    public const RANK_NAMED = 2;
    public const RANK_UNNAMED = 3;

    private CorridorService $corridor;
    private OvernightSource $stops;

    public function __construct(?CorridorService $corridor = null, ?OvernightSource $stops = null)
    {
        $this->corridor = $corridor ?? new CorridorService(LookAheadProviders::places());
        $this->stops = $stops ?? LookAheadProviders::overnight();
    }

    /**
     * @return array{results: list<array>, range_h: int, from_m: float, to_m: float}
     */
    public function search(RouteLine $line, float $fromM, int $rangeH, bool $large): array
    {
        $fromM = max(0.0, min($line->total, $fromM));
        $startS = $line->timeAt($fromM);
        $toM = max($fromM, $line->alongAtTime($startS + $rangeH * 3600));
        $results = [];

        foreach ($this->stopHits($line, $fromM, $toM) as $hit) {
            $results[] = $this->result($hit['stop'], 'stop:' . $hit['stop']['id'], 'stop', $hit, $line, $fromM, $startS);
        }

        $taken = array_values(array_filter(array_map(static fn (array $result): ?string => $result['osm_ref'], $results)));

        if ($toM > $fromM) {
            foreach ($this->corridor->places($line, $fromM, $toM, [Place::CAMPGROUND], self::OFF_ROUTE_M) as $hit) {
                $place = $hit['place'];
                $osmRef = $place['osm_type'] . ':' . $place['osm_id'];

                if (in_array($osmRef, $taken, true) || !self::takesVehicles($place, $large) || $this->isStop($place, $results)) {
                    continue;
                }

                $stop = [
                    'name' => (string) ($place['name'] ?? 'Unnamed campground'),
                    'brand' => $place['brand'],
                    'lat' => (float) $place['lat'],
                    'lng' => (float) $place['lng'],
                    'rv_hookups' => OvernightStop::UNKNOWN,
                    'hookup_types' => [],
                    'sites' => null,
                    'reservable' => OvernightStop::UNKNOWN,
                    'reservation_url' => null,
                    'source' => 'OpenStreetMap',
                    'status_source' => null,
                    'last_verified_at' => null,
                    'osm_ref' => $osmRef,
                ];
                $results[] = $this->result($stop, 'osm:' . $osmRef, 'campground', $hit, $line, $fromM, $startS);
            }
        }

        return [
            'results' => self::select($results, $rangeH * 3600),
            'range_h' => $rangeH,
            'from_m' => round($fromM, 1),
            'to_m' => round($toM, 1),
        ];
    }

    /**
     * Current overnight stops within OFF_ROUTE_M of the route between $fromM and $toM, each
     * once, with where along the route it is and how far off.
     *
     * @return list<array{stop: array, along_m: float, offset_m: float}>
     */
    public function stopHits(RouteLine $line, float $fromM, float $toM, float $bufferM = self::OFF_ROUTE_M): array
    {
        if ($toM <= $fromM) {
            return [];
        }

        $seen = [];
        $hits = [];

        foreach ($line->chunks($fromM, $toM, self::PIECE_M, $bufferM) as $chunk) {
            foreach ($this->stops->inBox($chunk['box']) as $stop) {
                if (isset($seen[$stop['id']])) {
                    continue;
                }

                $hit = $line->project($stop['lat'], $stop['lng'], max($fromM, $chunk['from_m'] - $bufferM * 2), min($toM, $chunk['to_m'] + $bufferM * 2), $bufferM);

                if ($hit['offset_m'] <= $bufferM) {
                    $seen[$stop['id']] = true;
                    $hits[] = ['stop' => $stop, 'along_m' => $hit['along_m'], 'offset_m' => $hit['offset_m']];
                }
            }
        }

        usort($hits, static fn (array $a, array $b): int => $a['along_m'] <=> $b['along_m']);

        return $hits;
    }

    /** "Love's", a brand, or a short name: the one or two words a stop is listed and spoken as. */
    public static function shortName(array $stop): string
    {
        $chain = TravelCenters::chain(['brand' => $stop['brand'] ?? null, 'name' => $stop['name'] ?? null]);

        if ($chain !== null) {
            return $chain['label'];
        }

        $name = (string) ($stop['name'] ?? '');

        if ($name !== '' && mb_strlen($name) <= self::LABEL_MAX) {
            return $name;
        }

        return (string) ($stop['brand'] ?? ($name !== '' ? mb_substr($name, 0, self::LABEL_MAX - 1) . '…' : 'Overnight stop'));
    }

    /**
     * Up to MAX_RESULTS places, soonest first: every confirmed-hookups stop, then the best place
     * in each of MAX_RESULTS equal stretches of the range, then the best of the rest.
     *
     * @param list<array> $results
     * @return list<array>
     */
    public static function select(array $results, int $rangeS): array
    {
        $soonest = static fn (array $a, array $b): int => $a['time_s'] <=> $b['time_s'] ?: $a['distance_m'] <=> $b['distance_m'];
        $best = static fn (array $a, array $b): int => $a['rank'] <=> $b['rank'] ?: $soonest($a, $b);
        usort($results, $best);
        $chosen = [];

        foreach ($results as $index => $result) {
            if ($result['rank'] === self::RANK_CONFIRMED && count($chosen) < self::MAX_RESULTS) {
                $chosen[$index] = $result;
            }
        }

        $stretch = max(1, $rangeS / self::MAX_RESULTS);

        for ($bin = 0; $bin < self::MAX_RESULTS && count($chosen) < self::MAX_RESULTS; $bin++) {
            foreach ($results as $index => $result) {
                if (!isset($chosen[$index]) && (int) floor($result['time_s'] / $stretch) === $bin) {
                    $chosen[$index] = $result;
                    break;
                }
            }
        }

        foreach ($results as $index => $result) {
            if (count($chosen) >= self::MAX_RESULTS) {
                break;
            }

            $chosen[$index] ??= $result;
        }

        $chosen = array_values($chosen);
        usort($chosen, $soonest);

        return $chosen;
    }

    /** OpenStreetMap says this campground turns the vehicle away (no caravans or motorhomes). */
    private static function takesVehicles(array $place, bool $large): bool
    {
        $tags = $place['tags'] ?? [];

        if (($tags['motorhome'] ?? null) === 'no' || (($tags['caravans'] ?? null) === 'no' && ($tags['motorhome'] ?? null) !== 'yes')) {
            return false;
        }

        // A large vehicle can't use a tents-only site.
        return !$large || ($tags['tents'] ?? null) !== 'only';
    }

    /** True when a campground is one of the overnight stops already found (by name and place). */
    private function isStop(array $place, array $results): bool
    {
        foreach ($results as $result) {
            if ($place['name'] !== null && mb_strtolower($place['name']) === mb_strtolower($result['name'])
                && RouteLine::distance([(float) $place['lat'], (float) $place['lng']], [$result['lat'], $result['lng']]) <= self::SAME_M) {
                return true;
            }
        }

        return false;
    }

    private function result(array $stop, string $ref, string $kind, array $hit, RouteLine $line, float $fromM, float $startS): array
    {
        $detourM = $hit['offset_m'] * self::DETOUR_FACTOR;
        $verified = $stop['last_verified_at'] ?? null;

        $rank = match (true) {
            $kind === 'stop' && $stop['rv_hookups'] === OvernightStop::YES => self::RANK_CONFIRMED,
            $kind === 'stop' => self::RANK_STOP,
            ($stop['osm_ref'] ?? null) !== null && $stop['name'] !== 'Unnamed campground' => self::RANK_NAMED,
            default => self::RANK_UNNAMED,
        };

        return [
            'ref' => $ref,
            'kind' => $kind,
            'rank' => $rank,
            'name' => (string) $stop['name'],
            'brand' => $stop['brand'] ?? null,
            'short_name' => self::shortName($stop),
            'along_m' => round($hit['along_m'], 1),
            'offset_m' => round($hit['offset_m'], 1),
            'distance_m' => round($hit['along_m'] - $fromM + $detourM, 1),
            'time_s' => (int) round($line->timeAt($hit['along_m']) - $startS + $detourM / self::DETOUR_SPEED_MPS),
            'rv_hookups' => (string) $stop['rv_hookups'],
            // Types only ever go with confirmed hookups (OvernightStopValidator).
            'hookup_types' => $stop['rv_hookups'] === OvernightStop::YES ? array_values($stop['hookup_types']) : [],
            'sites' => $stop['sites'] ?? null,
            'reservable' => (string) $stop['reservable'],
            'reservation_url' => $stop['reservation_url'] ?? null,
            'confirmed_by' => $stop['rv_hookups'] === OvernightStop::UNKNOWN ? null : ($stop['status_source'] ?? null),
            'last_verified' => $verified === null ? null : substr((string) $verified, 0, 10),
            'source' => (string) $stop['source'],
            'osm_ref' => $stop['osm_ref'] ?? null,
            'lat' => round((float) $stop['lat'], 6),
            'lng' => round((float) $stop['lng'], 6),
        ];
    }
}
