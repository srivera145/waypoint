<?php

namespace Keel\App\Services\RestAreas;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\Place;
use Keel\App\Models\RestAreaCheck;
use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\LookAhead\TravelCenters;

/**
 * Rest areas along a route, only those serving its direction of travel.
 *
 * Rest areas (highway=rest_area), service plazas (highway=services that aren't a chain's truck
 * stop: those are truck stops in Look Ahead) and state welcome centers within half a mile of the
 * route are checked by RestAreaDirections. Only "serves" makes the list; the rest are kept in
 * `excluded` with why, and every route's counts go to storage/logs/rest-areas.log, so how many
 * get dropped can be reviewed.
 *
 * Each rest area on the list knows how far it is to the next one in the same direction
 * (next_m), and stretches of GAP_M or more with none (from the start, between two, or to the
 * destination) are `gaps`.
 *
 * During a drive the whole route is worked out once and kept with it (navigation_sessions.
 * rest_areas_json, keyed to the route's polyline): a reroute, or a turn onto another highway by
 * way of one, makes a new route and so a new analysis, in the new direction.
 */
class RestAreaService
{
    /** A stretch this long with no rest area for the direction of travel is a gap (100 mi). */
    public const GAP_M = 100 * RouteLine::METRES_PER_MILE;

    /** Two entries this close along the route with the same answer are one rest area. */
    private const SAME_M = 0.5 * RouteLine::METRES_PER_MILE;

    /** Bump when the analysis changes, so stored ones are worked out again. */
    public const VERSION = 1;

    public const KIND_REST_AREA = 'rest_area';
    public const KIND_WELCOME = 'welcome_center';
    public const KIND_SERVICES = 'services';

    public const LOG = 'storage/logs/rest-areas.log';

    private CorridorService $corridor;
    private RestAreaDirections $directions;

    public function __construct(?CorridorService $corridor = null, ?RestAreaDirections $directions = null, private ?string $log = null)
    {
        $this->corridor = $corridor ?? new CorridorService();
        $this->directions = $directions ?? new RestAreaDirections();
        $this->log ??= dirname(__DIR__, 4) . '/' . self::LOG;
    }

    /** Identifies a route for the per-route columns: its polyline, and this analysis's version. */
    public static function routeKey(array $route): string
    {
        return sha1(self::VERSION . '|' . (string) ($route['polyline'] ?? ''));
    }

    /**
     * The analysis for a drive's current route: the stored one if it is for this route, else
     * worked out now and stored.
     */
    public function forSession(array $session, array $route, RouteLine $line): array
    {
        $key = self::routeKey($route);
        $stored = NavigationSession::perRoute($session, 'rest_areas_json', $key);

        if ($stored !== null) {
            return $stored;
        }

        $analysis = $this->analyse($line, $route) + ['route_key' => $key];
        $this->writeLog((int) $session['id'], $line->total, $analysis);

        // A routing outage is not stored: the next request tries again.
        if (!$analysis['incomplete']) {
            NavigationSession::savePerRoute((int) $session['id'], (int) $session['user_id'], 'rest_areas_json', $analysis);
        }

        return $analysis;
    }

    /**
     * Rest areas from $fromM to $toM along $line (all of it by default).
     *
     * @return array{rest_areas: list<array>, excluded: list<array>, gaps: list<array>, counts: array<string, int>, from_m: float, to_m: float, incomplete: bool}
     */
    public function analyse(RouteLine $line, array $route, float $fromM = 0.0, ?float $toM = null): array
    {
        $toM = min($line->total, $toM ?? $line->total);
        $hits = [];

        foreach ($this->corridor->places($line, $fromM, $toM, [Place::REST_AREA]) as $hit) {
            // A chain's travel center mapped as services is a truck stop, not a rest area.
            if (($hit['place']['tags']['highway'] ?? null) === 'services' && TravelCenters::chain($hit['place']) !== null) {
                continue;
            }

            $hits[] = $hit;
        }

        $included = [];
        $excluded = [];
        $counts = array_fill_keys(RestAreaCheck::RESULTS, 0);
        $incomplete = false;

        foreach ($this->directions->check($line, $route, $hits) as $check) {
            $counts[$check['result']]++;
            $incomplete = $incomplete || $check['reason'] === 'routing engine unavailable';
            $entry = self::entry($check);

            if ($check['result'] === RestAreaCheck::SERVES) {
                $included[] = $entry;
            } else {
                $excluded[] = $entry;
            }
        }

        $included = self::merged($included);
        // The same rest area as several objects is one line here too, per answer.
        $excluded = [...self::merged(array_values(array_filter($excluded, static fn (array $e): bool => $e['result'] === RestAreaCheck::OTHER_WAY))), ...self::merged(array_values(array_filter($excluded, static fn (array $e): bool => $e['result'] === RestAreaCheck::UNKNOWN)))];
        usort($excluded, static fn (array $a, array $b): int => $a['along_m'] <=> $b['along_m']);

        foreach ($included as $index => &$entry) {
            $next = $included[$index + 1] ?? null;
            $entry['next_m'] = $next === null ? null : round($next['along_m'] - $entry['along_m'], 1);
        }
        unset($entry);

        return [
            'rest_areas' => $included,
            'excluded' => $excluded,
            'gaps' => self::gaps($included, $fromM, $toM, $line->total),
            'counts' => $counts,
            'from_m' => round($fromM, 1),
            'to_m' => round($toM, 1),
            'incomplete' => $incomplete,
        ];
    }

    /** One checked hit as stored: what the list and the log need, nothing more. */
    private static function entry(array $check): array
    {
        $place = $check['place'];
        $tags = (array) ($place['tags'] ?? []);

        return [
            'place_id' => isset($place['id']) ? (int) $place['id'] : null,
            'osm_ref' => $place['osm_type'] . ':' . $place['osm_id'],
            'name' => $place['name'] ?? null,
            'kind' => self::kind($place),
            'along_m' => round($check['along_m'], 1),
            'offset_m' => round($check['offset_m'], 1),
            'lat' => round((float) $place['lat'], 6),
            'lng' => round((float) $place['lng'], 6),
            'direction' => $check['direction'],
            'name_direction' => $check['name_direction'],
            'result' => $check['result'],
            'reason' => $check['reason'],
            'detour_m' => $check['detour_m'],
            'backtrack_m' => $check['backtrack_m'],
            'amenities' => self::amenities($tags),
        ];
    }

    public static function kind(array $place): string
    {
        $tags = (array) ($place['tags'] ?? []);

        // Named as one, or an information office that isn't also mapped as a rest area.
        if (preg_match('/welcome cent|information cent|visitor cent/i', (string) ($place['name'] ?? ''))
            || (($tags['tourism'] ?? null) === 'information' && !isset($tags['highway']))) {
            return self::KIND_WELCOME;
        }

        return ($tags['highway'] ?? null) === 'services' ? self::KIND_SERVICES : self::KIND_REST_AREA;
    }

    /**
     * What the rest area has, as OSM tags it, in a fixed order: never more than the data says.
     *
     * @return list<string>
     */
    public static function amenities(array $tags): array
    {
        $yes = static fn (?string $value): bool => in_array(strtolower((string) $value), ['yes', 'designated', 'leashed', 'outside'], true);
        $count = static fn (?string $value): int => is_numeric($value) ? (int) $value : 0;
        $list = [];

        if ($yes($tags['toilets'] ?? null)) {
            $list[] = 'Restrooms';
        }

        $trucks = $yes($tags['hgv'] ?? null) || $count($tags['capacity:hgv'] ?? null) > 0;
        $rvs = $yes($tags['caravans'] ?? null) || $yes($tags['motorhome'] ?? null) || $count($tags['capacity:caravans'] ?? null) > 0 || $count($tags['capacity:motorhome'] ?? null) > 0;

        if ($trucks && $rvs) {
            $list[] = 'RV and truck parking';
        } elseif ($trucks) {
            $list[] = 'Truck parking';
        } elseif ($rvs) {
            $list[] = 'RV parking';
        }

        if ($yes($tags['dog'] ?? null)) {
            $list[] = 'Pet area';
        }

        if ($yes($tags['drinking_water'] ?? null)) {
            $list[] = 'Drinking water';
        }

        if (($tags['opening_hours'] ?? null) === '24/7') {
            $list[] = 'Open 24 hours';
        }

        $overnight = strtolower((string) ($tags['overnight'] ?? ''));
        $maxstay = trim((string) ($tags['maxstay'] ?? ''));

        if ($overnight === 'no') {
            $list[] = 'No overnight parking';
        } elseif ($overnight === 'yes') {
            $list[] = 'Overnight parking allowed';
        }

        if ($maxstay !== '' && mb_strlen($maxstay) <= 20) {
            $list[] = 'Stay limit: ' . preg_replace('/\b(\d+) ?h(ours?)?\b/i', '$1 hours', $maxstay);
        }

        return $list;
    }

    /**
     * Several OSM objects for one rest area (its area and a node, the parking and the
     * building): one entry, the named or welcome-center one, with what all of them have.
     *
     * @param list<array> $entries along the route
     * @return list<array>
     */
    private static function merged(array $entries): array
    {
        usort($entries, static fn (array $a, array $b): int => $a['along_m'] <=> $b['along_m']);
        $merged = [];

        foreach ($entries as $entry) {
            $last = count($merged) - 1;

            if ($last >= 0 && $entry['along_m'] - $merged[$last]['along_m'] <= self::SAME_M) {
                $keep = self::better($entry, $merged[$last]) ? $entry : $merged[$last];
                $keep['amenities'] = array_values(array_unique([...$merged[$last]['amenities'], ...$entry['amenities']]));
                $keep['along_m'] = min($entry['along_m'], $merged[$last]['along_m']);
                $merged[$last] = $keep;
                continue;
            }

            $merged[] = $entry;
        }

        return $merged;
    }

    private static function better(array $a, array $b): bool
    {
        $score = static fn (array $entry): int => ($entry['kind'] === self::KIND_WELCOME ? 2 : 0) + ($entry['name'] !== null ? 1 : 0);

        return $score($a) > $score($b);
    }

    /**
     * Stretches of GAP_M or more with no rest area in the direction of travel, from $fromM (or
     * the last rest area) to the next (or the destination, when it is in range).
     *
     * @param list<array> $included along the route
     * @return list<array{from_m: float, to_m: float, length_m: float, after: ?string, to_destination: bool}>
     */
    public static function gaps(array $included, float $fromM, float $toM, float $routeTotal): array
    {
        $gaps = [];
        $at = $fromM;
        $after = null;

        foreach ([...$included, null] as $entry) {
            $end = $entry === null ? $toM : $entry['along_m'];
            $toDestination = $entry === null && $toM >= $routeTotal - 1;

            if ($end - $at >= self::GAP_M && ($entry !== null || $toDestination)) {
                $gaps[] = ['from_m' => round($at, 1), 'to_m' => round($end, 1), 'length_m' => round($end - $at, 1), 'after' => $after, 'to_destination' => $toDestination];
            }

            if ($entry !== null) {
                $at = $entry['along_m'];
                $after = $entry['osm_ref'];
            }
        }

        return $gaps;
    }

    private function writeLog(int $sessionId, float $routeM, array $analysis): void
    {
        if ($this->log === '') {
            return;
        }

        $line = json_encode([
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'session' => $sessionId,
            'route_mi' => round($routeM / RouteLine::METRES_PER_MILE, 1),
            'shown' => count($analysis['rest_areas']),
            'checked' => $analysis['counts'],
            'unknown_direction' => $analysis['counts'][RestAreaCheck::UNKNOWN],
            'incomplete' => $analysis['incomplete'],
        ], JSON_UNESCAPED_SLASHES) . "\n";

        @mkdir(dirname($this->log), 0775, true);
        @file_put_contents($this->log, $line, FILE_APPEND | LOCK_EX);
    }
}
