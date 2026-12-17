<?php

namespace Keel\App\Services\Discovery;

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
use Keel\App\Services\Trivia\LocationContext;

/**
 * Where along a route Discovery has something to say, worked out on the server from the route
 * alone (the browser only ever sends how far along it is):
 *   state     the route crosses into a state ("Welcome to Texas")
 *   town      it enters a city or town: OpenStreetMap's boundaries, as the geocoder places
 *             each point (its "city"; never a neighbourhood or district)
 *   landmark  it passes a notable landmark within LANDMARK_M (places table)
 *
 * The route is reverse geocoded every SAMPLE_M (all at once), and each state line is narrowed
 * down by halving the stretch between the two samples either side of it. A town must cover two
 * samples in a row (so a side street's address can't make one), and the town the drive starts
 * in isn't "entered".
 *
 * Each trigger can be spoken from along_m until until_m: a state for its first 30 miles, a town
 * while the route is in it, a landmark from half a mile before it to a mile after. Triggers too
 * close together are thinned (a state line is always kept), so facts are only written for
 * places that could be said.
 */
class DiscoveryPlanner
{
    public const SAMPLE_M = 1000.0;

    /** Notable landmarks within this distance of the route (3 mi). */
    public const LANDMARK_M = 3 * RouteLine::METRES_PER_MILE;

    /** A state's facts may be said in its first 30 miles. */
    public const STATE_WINDOW_M = 30 * RouteLine::METRES_PER_MILE;

    /** A landmark is said from half a mile before the route passes it... */
    public const LANDMARK_BEFORE_M = 0.5 * RouteLine::METRES_PER_MILE;

    /** ...to a mile after. */
    public const LANDMARK_AFTER_M = 1.0 * RouteLine::METRES_PER_MILE;

    /** Towns and landmarks at least this much driving apart (state lines are always kept). */
    public const MIN_GAP_S = 240;

    /** Landmarks at least this much driving apart. */
    public const LANDMARK_GAP_S = 900;

    /** Halvings that narrow a state line down (1 km / 16 = about 60 m). */
    private const STATE_STEPS = 4;

    /** Halvings for a town's edge (about 250 m). */
    private const TOWN_STEPS = 2;

    /** Landmark kinds worth a fact, best first. Lakes, memorials and viewpoints are too many. */
    public const LANDMARK_KINDS = ['battlefield', 'fort', 'monument', 'museum', 'arch', 'waterfall', 'hot spring', 'attraction', 'ruins', 'peak'];

    public const VERSION = 1;

    private ?GeocodingProvider $geocoder;
    private PlaceSource $places;

    public function __construct(?GeocodingProvider $geocoder = null, ?PlaceSource $places = null)
    {
        $this->geocoder = $geocoder;
        $this->places = $places ?? LookAheadProviders::places();
    }

    public static function routeKey(array $route): string
    {
        return sha1('discovery|' . self::VERSION . '|' . (string) ($route['polyline'] ?? ''));
    }

    /**
     * @return array{triggers: list<array>, stats: array<string, int>}
     * @throws GeocodingException when the geocoder can't be reached at all
     */
    public function plan(RouteLine $line): array
    {
        $alongs = range(0.0, $line->total, self::SAMPLE_M);

        if (end($alongs) < $line->total) {
            $alongs[] = $line->total;
        }

        $points = array_map(static fn (float $along): array => $line->pointAt($along), $alongs);
        $answers = $this->geocoder()->reverseMany($points);
        $samples = [];

        foreach ($alongs as $index => $along) {
            $place = $answers[$index] ?? null;
            $samples[] = ['along_m' => $along, 'state' => $place?->state, 'county' => $place?->county, 'city' => $place?->city];
        }

        $states = $this->states($line, $samples);
        $towns = $this->towns($line, $samples);
        $landmarks = $this->landmarks($line, $samples);
        $kept = self::thin($line, [...$states, ...$towns, ...$landmarks]);

        return [
            'triggers' => $kept,
            'stats' => [
                'samples' => count($samples),
                'states' => count($states),
                'towns' => count($towns),
                'landmarks' => count($landmarks),
                'kept' => count($kept),
            ],
        ];
    }

    /** Crossings into a state, each narrowed down to about 60 m. */
    private function states(RouteLine $line, array $samples): array
    {
        $triggers = [];
        $current = null;
        $lastAt = null;

        foreach ($samples as $index => $sample) {
            if ($sample['state'] === null) {
                continue;
            }

            if ($current === null) {
                $current = $sample['state'];
                $lastAt = $index;
                continue;
            }

            // A new state, there for two samples (or at the end of the route): a crossing.
            $next = $samples[$index + 1]['state'] ?? $sample['state'];

            if ($sample['state'] !== $current && ($next === $sample['state'] || $index === count($samples) - 1)) {
                $crossing = $this->narrow($line, $samples[$lastAt]['along_m'], $sample['along_m'], static fn (?PlaceResult $place): bool => $place?->state === $sample['state'], self::STATE_STEPS);
                $triggers[] = $this->trigger('state', $sample['state'], $sample, $line, $crossing, 0.0) + ['until_m' => min($line->total, $crossing + self::STATE_WINDOW_M)];
                $current = $sample['state'];
            }

            if ($sample['state'] === $current) {
                $lastAt = $index;
            }
        }

        // A state's window ends at the next state line.
        foreach ($triggers as $i => &$trigger) {
            if (isset($triggers[$i + 1])) {
                $trigger['until_m'] = min($trigger['until_m'], $triggers[$i + 1]['along_m']);
            }
        }
        unset($trigger);

        return $triggers;
    }

    /** Entries into a town: two samples in a row or more, not the one the drive starts in, each once. */
    private function towns(RouteLine $line, array $samples): array
    {
        $triggers = [];
        $seen = [];
        $startCity = $samples[0]['city'] ?? null;

        if ($startCity !== null) {
            $seen[mb_strtolower(($samples[0]['state'] ?? '') . '|' . $startCity)] = true;
        }

        $count = count($samples);

        for ($i = 0; $i < $count; $i++) {
            $city = $samples[$i]['city'];

            if ($city === null) {
                continue;
            }

            $end = $i;

            while ($end + 1 < $count && $samples[$end + 1]['city'] === $city) {
                $end++;
            }

            // Two states can each have an Anthony: the key is the state and the town.
            $key = mb_strtolower(($samples[$i]['state'] ?? '') . '|' . $city);

            if (!isset($seen[$key]) && $end > $i) {
                $seen[$key] = true;
                $entry = $i === 0 ? 0.0 : $this->narrow($line, $samples[$i - 1]['along_m'], $samples[$i]['along_m'], static fn (?PlaceResult $place): bool => $place?->city === $city, self::TOWN_STEPS);
                $until = min($line->total, $samples[$end]['along_m'] + self::SAMPLE_M / 2);
                $triggers[] = $this->trigger('town', $city, $samples[$i], $line, $entry, 0.0) + ['until_m' => max($until, min($line->total, $entry + 2 * RouteLine::METRES_PER_MILE))];
            } elseif ($end > $i) {
                $seen[$key] = true;
            }

            $i = $end;
        }

        return $triggers;
    }

    /** Notable landmarks near the route, the best kind first within the same stretch. */
    private function landmarks(RouteLine $line, array $samples): array
    {
        $triggers = [];
        $corridor = new CorridorService($this->places);

        foreach ($corridor->places($line, 0.0, $line->total, [Place::LANDMARK], self::LANDMARK_M) as $hit) {
            $place = $hit['place'];
            $kind = PlaceImporter::landmarkKind((array) $place['tags']);

            if (($place['name'] ?? '') === '' || !in_array($kind, self::LANDMARK_KINDS, true)) {
                continue;
            }

            $sample = $samples[(int) min(count($samples) - 1, max(0, round($hit['along_m'] / self::SAMPLE_M)))];
            $trigger = $this->trigger('landmark', (string) $place['name'], $sample, $line, max(0.0, $hit['along_m'] - self::LANDMARK_BEFORE_M), $hit['offset_m']);
            $trigger['place_ref'] = 'osm:' . $place['osm_type'] . $place['osm_id'];
            $trigger['key'] = 'landmark:' . $place['osm_type'] . $place['osm_id'];
            $trigger['landmark_kind'] = $kind;
            $trigger['until_m'] = min($line->total, $hit['along_m'] + self::LANDMARK_AFTER_M);
            $triggers[] = $trigger;
        }

        return $triggers;
    }

    private function trigger(string $kind, string $name, array $sample, RouteLine $line, float $alongM, float $offsetM): array
    {
        $state = $kind === 'state' ? $name : $sample['state'];
        $stateKey = $state === null ? 'us' : LocationContext::slug($state);
        $county = $kind === 'state' ? null : $sample['county'];
        $ref = match ($kind) {
            'state' => 'state:' . $stateKey,
            'town' => 'town:' . $stateKey . ':' . LocationContext::slug($name),
            default => '',
        };

        return [
            'key' => $ref,
            'kind' => $kind,
            'name' => $name,
            'place_ref' => $ref,
            'state' => $state,
            'county' => $county,
            'region_key' => $county === null ? $stateKey : $stateKey . ':' . LocationContext::slug($county),
            'along_m' => round($alongM, 1),
            'offset_m' => round($offsetM, 1),
            'time_s' => (int) round($line->timeAt($alongM)),
        ];
    }

    /**
     * Thins triggers that would come too close together, so facts are only written for places
     * that could be said. State lines always stay. Towns entered within MIN_GAP_S of each other
     * keep the one the route is in longest (El Paso over the villages before it). Landmarks keep
     * the best kind, LANDMARK_GAP_S apart and MIN_GAP_S from a town's edge. A town just past a
     * state line stays: it can be said any time while the route is in it.
     *
     * @return list<array> in route order
     */
    public static function thin(RouteLine $line, array $triggers): array
    {
        $rank = static fn (array $t): int => match ($t['kind']) {
            'state' => 0,
            'town' => 1,
            default => 2 + (int) array_search($t['landmark_kind'] ?? 'peak', self::LANDMARK_KINDS, true),
        };
        $length = static fn (array $t): float => $t['until_m'] - $t['along_m'];

        usort($triggers, static fn (array $a, array $b): int => $rank($a) <=> $rank($b) ?: ($a['kind'] === 'town' ? $length($b) <=> $length($a) : 0) ?: $a['along_m'] <=> $b['along_m']);
        $kept = [];

        foreach ($triggers as $trigger) {
            foreach ($kept as $other) {
                $gap = abs($trigger['time_s'] - $other['time_s']);
                $clash = match ($trigger['kind']) {
                    'town' => $other['kind'] === 'town' && $gap < self::MIN_GAP_S,
                    'landmark' => ($other['kind'] === 'town' && $gap < self::MIN_GAP_S) || ($other['kind'] === 'landmark' && $gap < self::LANDMARK_GAP_S),
                    default => false,
                };

                if ($clash) {
                    continue 2;
                }
            }

            $kept[] = $trigger;
        }

        usort($kept, static fn (array $a, array $b): int => $a['along_m'] <=> $b['along_m']);

        return $kept;
    }

    /**
     * Narrows the point between $lowM (where $inside is false) and $highM (true) by halving,
     * $steps times; the first point known inside.
     *
     * @param \Closure(?PlaceResult): bool $inside
     */
    private function narrow(RouteLine $line, float $lowM, float $highM, \Closure $inside, int $steps): float
    {
        for ($i = 0; $i < $steps; $i++) {
            $mid = ($lowM + $highM) / 2;

            try {
                [$lat, $lng] = $line->pointAt($mid);
                $place = $this->geocoder()->reverse(round($lat, 5), round($lng, 5));
            } catch (GeocodingException) {
                break;
            }

            if ($inside($place)) {
                $highM = $mid;
            } else {
                $lowM = $mid;
            }
        }

        return $highM;
    }

    private function geocoder(): GeocodingProvider
    {
        return $this->geocoder ??= GeocodingProviders::resolve();
    }
}
