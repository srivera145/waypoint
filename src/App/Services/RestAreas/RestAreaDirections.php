<?php

namespace Keel\App\Services\RestAreas;

use Keel\App\Models\RestAreaCheck;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Routing\RoutingException;
use Keel\App\Services\Routing\RoutingProvider;
use Keel\App\Services\Routing\RoutingProviders;

/**
 * Which rest areas serve a route's direction of travel, from the road network.
 *
 * For each rest area near the route, the routing engine is asked for the shortest drive from a
 * point on the route LEAD_M before it (on the route's own carriageway: the point keeps the
 * route's heading) through the rest area (joined only on a service road or smaller, never a
 * ramp or the highway) to a point LEAD_M after it, again at the route's heading. Then:
 *   - the path goes backwards along the route by more than MAX_BACKTRACK_M: the only way in
 *     is to turn around at an exit, so the rest area serves the other direction (other_way);
 *   - the path is more than MAX_DETOUR_M longer than the route between the two points: the
 *     same, by a loop that doesn't come back along the route (other_way);
 *   - no path at all, or nothing to join near the rest area: unknown;
 *   - otherwise the entrance is reachable from this carriageway and the exit comes back onto
 *     it: serves. A rest area in the median or on an overpass, reachable from both
 *     carriageways, passes for both directions.
 * The rest area's own OSM tags back this up where they name a direction ("Rest Area I-10 (West
 * Bound)", destination "Eastbound"): a name saying the opposite of the road network's answer
 * makes it unknown, so it is never shown.
 *
 * Every answer is stored (rest_area_checks) and reused for CACHE_DAYS by later routes passing
 * the same rest area in the same direction (heading within HEADING_MATCH_DEG).
 */
class RestAreaDirections
{
    /** The route points the check drives from and to, this far before and after the rest area. */
    public const LEAD_M = 3000.0;

    /** The rest area is joined on a minor road within this distance of its point. */
    public const RADIUS_M = 400.0;

    /**
     * Going backwards along the route by more than this is turning around. A rest area or
     * welcome center off an exit, across the highway, comes back a few hundred metres (466 and
     * 516 m on I-10 in Louisiana); one on the far carriageway can only be left the wrong way and
     * goes back a whole interchange (1.7 km and more on the same road).
     */
    public const MAX_BACKTRACK_M = 1000.0;

    /** A path this much longer than the route between the two points isn't a way in and out. */
    public const MAX_DETOUR_M = 4000.0;

    public const HEADING_MATCH_DEG = 25.0;

    public const CACHE_DAYS = 30;

    /** The route's general direction is taken over this far each side (for "Eastbound"). */
    private const DIRECTION_SPAN_M = 8000.0;

    private const OPPOSITE = ['east' => 'west', 'west' => 'east', 'north' => 'south', 'south' => 'north'];

    private ?RoutingProvider $routing;

    public function __construct(?RoutingProvider $routing = null, private bool $cache = true)
    {
        $this->routing = $routing;
    }

    /**
     * Checks each hit (CorridorService::places() shape) against $line. Each comes back with
     * result, reason, detour_m, backtrack_m, name_direction, direction (the way the route is
     * travelling there: north, south, east or west), heading and cached.
     *
     * @param list<array{place: array, along_m: float, offset_m: float}> $hits
     * @param array $route the route the line was made from (its maneuvers name the roads)
     * @return list<array>
     */
    public function check(RouteLine $line, array $route, array $hits): array
    {
        $checked = [];
        $requests = [];

        foreach ($hits as $index => $hit) {
            $place = $hit['place'];
            $heading = self::heading($line, $hit['along_m']);
            $direction = self::travelDirection($line, $hit['along_m'], self::roadNamesAt($route, $line, $hit['along_m']));
            $nameDirection = self::nameDirection(['name' => $place['name'] ?? null] + (array) ($place['tags'] ?? []));
            $base = $hit + ['heading' => round($heading, 1), 'direction' => $direction, 'name_direction' => $nameDirection, 'cached' => false];
            $cached = $this->cache && isset($place['id']) ? RestAreaCheck::recent((int) $place['id'], $heading, self::HEADING_MATCH_DEG, self::CACHE_DAYS) : null;

            if ($cached !== null) {
                $checked[$index] = $base + self::againstName([
                    'result' => $cached['result'],
                    'reason' => $cached['reason'],
                    'detour_m' => $cached['detour_m'],
                    'backtrack_m' => $cached['backtrack_m'],
                ], $nameDirection, $direction) + ['cached' => true];
                $checked[$index]['cached'] = true;
                continue;
            }

            $fromM = max(0.0, $hit['along_m'] - self::LEAD_M);
            $toM = min($line->total, $hit['along_m'] + self::LEAD_M);
            [$fromLat, $fromLng] = $line->pointAt($fromM);
            [$toLat, $toLng] = $line->pointAt($toM);
            $checked[$index] = $base + ['from_m' => $fromM, 'to_m' => $toM];
            $requests[$index] = [
                'from' => ['lat' => $fromLat, 'lng' => $fromLng, 'heading' => self::heading($line, $fromM)],
                'via' => ['lat' => (float) $place['lat'], 'lng' => (float) $place['lng'], 'radius_m' => self::RADIUS_M],
                'to' => ['lat' => $toLat, 'lng' => $toLng, 'heading' => self::heading($line, $toM)],
            ];
        }

        $paths = [];
        $failed = false;

        if ($requests !== []) {
            try {
                $paths = ($this->routing ??= RoutingProviders::resolve())->accessPaths($requests);
            } catch (RoutingException $exception) {
                error_log('[Waypoint] Rest areas: the routing engine could not be asked: ' . $exception->getMessage());
                $failed = true;
            }
        }

        foreach ($requests as $index => $request) {
            $hit = $checked[$index];

            if ($failed) {
                // Not stored: the engine being down says nothing about the rest area.
                $checked[$index] = $hit + ['result' => RestAreaCheck::UNKNOWN, 'reason' => 'routing engine unavailable', 'detour_m' => null, 'backtrack_m' => null];
                continue;
            }

            $verdict = self::judge($paths[$index] ?? null, $line, $hit['from_m'], $hit['to_m']);

            if ($this->cache && isset($hit['place']['id'])) {
                // The record is a cache and a log: failing to write it costs nothing else.
                try {
                    RestAreaCheck::record([
                        'place_id' => (int) $hit['place']['id'],
                        'heading' => $hit['heading'],
                        'name_direction' => $hit['name_direction'],
                    ] + $verdict);
                } catch (\Throwable $exception) {
                    error_log('[Waypoint] Rest areas: a check could not be recorded: ' . $exception->getMessage());
                }
            }

            $checked[$index] = $hit + self::againstName($verdict, $hit['name_direction'], $hit['direction']);
        }

        ksort($checked);

        return array_values($checked);
    }

    /**
     * The road network's answer for one path (null: none found).
     *
     * @param ?array{length_m: float, points: list<array{0: float, 1: float}>} $path
     * @return array{result: string, reason: string, detour_m: ?float, backtrack_m: ?float}
     */
    public static function judge(?array $path, RouteLine $line, float $fromM, float $toM): array
    {
        if ($path === null || count($path['points']) < 2) {
            return ['result' => RestAreaCheck::UNKNOWN, 'reason' => 'no access road found from the route', 'detour_m' => null, 'backtrack_m' => null];
        }

        $detour = max(0.0, $path['length_m'] - ($toM - $fromM));
        $furthest = -INF;
        $backtrack = 0.0;
        $low = max(0.0, $fromM - 2 * self::LEAD_M);
        $high = min($line->total, $toM + 2 * self::LEAD_M);

        foreach ($path['points'] as [$lat, $lng]) {
            $along = $line->project((float) $lat, (float) $lng, $low, $high)['along_m'];
            $furthest = max($furthest, $along);
            $backtrack = max($backtrack, $furthest - $along);
        }

        $detour = round($detour);
        $backtrack = round($backtrack);

        if ($backtrack > self::MAX_BACKTRACK_M) {
            return ['result' => RestAreaCheck::OTHER_WAY, 'reason' => sprintf('only reachable by turning around (goes %d m back along the route)', $backtrack), 'detour_m' => $detour, 'backtrack_m' => $backtrack];
        }

        if ($detour > self::MAX_DETOUR_M) {
            return ['result' => RestAreaCheck::OTHER_WAY, 'reason' => sprintf('no direct way in and back out (a %d m detour)', $detour), 'detour_m' => $detour, 'backtrack_m' => $backtrack];
        }

        return ['result' => RestAreaCheck::SERVES, 'reason' => sprintf('entrance and exit on this carriageway (%d m detour)', $detour), 'detour_m' => $detour, 'backtrack_m' => $backtrack];
    }

    /** The name's direction can only take away: one saying the opposite way makes it unknown. */
    private static function againstName(array $verdict, ?string $nameDirection, string $direction): array
    {
        if ($nameDirection === null) {
            return $verdict;
        }

        if ($verdict['result'] === RestAreaCheck::SERVES && $nameDirection === self::OPPOSITE[$direction]) {
            return ['result' => RestAreaCheck::UNKNOWN, 'reason' => "its name says {$nameDirection}bound but the road network says {$direction}bound"] + $verdict;
        }

        if ($verdict['result'] === RestAreaCheck::SERVES && $nameDirection === $direction) {
            return ['reason' => $verdict['reason'] . "; its name says {$nameDirection}bound too"] + $verdict;
        }

        return $verdict;
    }

    /** Degrees clockwise from north that the route is heading at $alongM. */
    public static function heading(RouteLine $line, float $alongM, float $spanM = 40.0): float
    {
        $from = $line->pointAt(max(0.0, $alongM - $spanM));
        $to = $line->pointAt(min($line->total, $alongM + $spanM));

        if ($from === $to) {
            $from = $line->pointAt(max(0.0, $alongM - 4 * $spanM));
            $to = $line->pointAt(min($line->total, $alongM + 4 * $spanM));
        }

        return self::bearing($from, $to);
    }

    /** @param array{0: float, 1: float} $from @param array{0: float, 1: float} $to */
    public static function bearing(array $from, array $to): float
    {
        $rad = M_PI / 180;
        $dLng = ($to[1] - $from[1]) * $rad;
        $y = sin($dLng) * cos($to[0] * $rad);
        $x = cos($from[0] * $rad) * sin($to[0] * $rad) - sin($from[0] * $rad) * cos($to[0] * $rad) * cos($dLng);

        return fmod(atan2($y, $x) / $rad + 360.0, 360.0);
    }

    /**
     * The way the route is going at $alongM, as signs say it: "I 10 East" in the road's name
     * says east; an Interstate or US route says east or west when its number is even and north
     * or south when odd (whichever is nearer the route's general heading); any other road, the
     * nearest of the four.
     *
     * @param list<string> $roadNames
     */
    public static function travelDirection(RouteLine $line, float $alongM, array $roadNames): string
    {
        foreach ($roadNames as $name) {
            if (preg_match('/\b(?:I|US|SR|Interstate|Highway|Hwy)[- ]?\d+\w?\s+(North|South|East|West)\b/i', $name, $match)) {
                return strtolower($match[1]);
            }
        }

        $bearing = self::bearing($line->pointAt(max(0.0, $alongM - self::DIRECTION_SPAN_M)), $line->pointAt(min($line->total, $alongM + self::DIRECTION_SPAN_M)));
        $east = sin($bearing * M_PI / 180);
        $north = cos($bearing * M_PI / 180);

        foreach ($roadNames as $name) {
            if (preg_match('/\b(?:I|US|Interstate|U\.S\.)[- ]?(\d+)\b/i', $name, $match)) {
                return (int) $match[1] % 2 === 0 ? ($east >= 0 ? 'east' : 'west') : ($north >= 0 ? 'north' : 'south');
            }
        }

        if (abs($east) >= abs($north)) {
            return $east >= 0 ? 'east' : 'west';
        }

        return $north >= 0 ? 'north' : 'south';
    }

    /** The direction a rest area's name or tags give ("West Bound", "EB", destination "Eastbound"), or null. */
    public static function nameDirection(array $tags): ?string
    {
        $words = ['north' => 'north', 'south' => 'south', 'east' => 'east', 'west' => 'west', 'n' => 'north', 's' => 'south', 'e' => 'east', 'w' => 'west'];
        $found = [];

        foreach (['name', 'destination', 'description', 'direction', 'ref'] as $key) {
            $text = (string) ($tags[$key] ?? '');

            if ($text === '') {
                continue;
            }

            if (preg_match_all('/\b(north|south|east|west)[\s-]?bound\b/i', $text, $matches)) {
                foreach ($matches[1] as $word) {
                    $found[$words[strtolower($word)]] = true;
                }
            }

            if (preg_match_all('/\b([NSEW])\/?B\b/', $text, $matches)) {
                foreach ($matches[1] as $letter) {
                    $found[$words[strtolower($letter)]] = true;
                }
            }

            if ($key === 'direction' && isset($words[strtolower(trim($text))]) && strlen(trim($text)) > 1) {
                $found[$words[strtolower(trim($text))]] = true;
            }
        }

        // Both ways named ("Eastbound and Westbound"): it says nothing about one direction.
        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /**
     * The names of the road the route is on at $alongM, from the maneuver whose stretch holds it.
     *
     * @return list<string>
     */
    public static function roadNamesAt(array $route, RouteLine $line, float $alongM): array
    {
        $names = [];
        $last = count($line->along) - 1;

        foreach ((array) ($route['maneuvers'] ?? []) as $maneuver) {
            $begin = min($last, max(0, (int) ($maneuver['begin_shape_index'] ?? 0)));

            if ($line->along[$begin] > $alongM) {
                break;
            }

            $names = array_values(array_map('strval', (array) ($maneuver['street_names'] ?? [])));
        }

        return $names;
    }
}
