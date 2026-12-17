<?php

namespace Keel\App\Services\LookAhead;

use Keel\App\Services\Routing\Polyline;

/**
 * A route as a measured line: where each point is along it, how long it takes to get there,
 * and how far any place is from it. The same great-circle distances as nav-engine.js, so a
 * distance along the route means the same thing on the server and in the browser.
 *
 * Distances off the line use a flat projection around the place, which is accurate to well
 * under a metre at the few-mile scale Look Ahead works at.
 */
class RouteLine
{
    public const EARTH_RADIUS_M = 6371008.8;
    public const METRES_PER_MILE = 1609.344;

    /** @var list<array{0: float, 1: float}> [lat, lng] */
    public readonly array $points;

    /** @var list<float> metres along the line at each point */
    public readonly array $along;

    public readonly float $total;

    /** @var list<float> seconds from the start at each point */
    private array $seconds;

    /**
     * @param list<array{0: float, 1: float}> $points [lat, lng]
     * @param list<array> $maneuvers Maneuver::toArray() shapes: time_s over begin..end shape index
     * @param ?float $durationS when there are no maneuvers, spread evenly over the distance
     */
    public function __construct(array $points, array $maneuvers = [], ?float $durationS = null)
    {
        if (count($points) < 2) {
            throw new \InvalidArgumentException('A route line needs at least two points.');
        }

        $this->points = array_values($points);
        $along = [0.0];

        for ($i = 1, $n = count($this->points); $i < $n; $i++) {
            $along[] = $along[$i - 1] + self::distance($this->points[$i - 1], $this->points[$i]);
        }

        $this->along = $along;
        $this->total = end($along);
        $this->seconds = $this->timeline($maneuvers, $durationS);
    }

    /** From a navigation route or a planned option: polyline, maneuvers, duration. */
    public static function fromRoute(array $route): self
    {
        return new self(
            Polyline::decode((string) $route['polyline'], (int) ($route['polyline_precision'] ?? Polyline::PRECISION)),
            array_values(array_filter((array) ($route['maneuvers'] ?? []), 'is_array')),
            isset($route['duration_s']) ? (float) $route['duration_s'] : (isset($route['summary']['duration_s']) ? (float) $route['summary']['duration_s'] : null),
        );
    }

    /** Great-circle metres between two [lat, lng] points. */
    public static function distance(array $a, array $b): float
    {
        $rad = M_PI / 180;
        $dLat = ($b[0] - $a[0]) * $rad;
        $dLng = ($b[1] - $a[1]) * $rad;
        $h = sin($dLat / 2) ** 2 + cos($a[0] * $rad) * cos($b[0] * $rad) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($h)));
    }

    /** Seconds from the start of the route to $alongM. */
    public function timeAt(float $alongM): float
    {
        [$i, $t] = $this->locate($alongM);

        return $this->seconds[$i] + ($this->seconds[$i + 1] - $this->seconds[$i]) * $t;
    }

    /**
     * How far along the route the vehicle is $seconds from the start: the inverse of timeAt().
     * Past the end of the route, the end.
     */
    public function alongAtTime(float $seconds): float
    {
        $count = count($this->seconds);

        if ($seconds <= 0.0) {
            return 0.0;
        }

        if ($seconds >= $this->seconds[$count - 1]) {
            return $this->total;
        }

        $low = 0;
        $high = $count - 2;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);

            if ($this->seconds[$mid] <= $seconds) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        $span = $this->seconds[$low + 1] - $this->seconds[$low];
        $t = $span > 0 ? ($seconds - $this->seconds[$low]) / $span : 0.0;

        return $this->along[$low] + ($this->along[$low + 1] - $this->along[$low]) * $t;
    }

    /** @return array{0: float, 1: float} [lat, lng] at $alongM */
    public function pointAt(float $alongM): array
    {
        [$i, $t] = $this->locate($alongM);
        [$lat1, $lng1] = $this->points[$i];
        [$lat2, $lng2] = $this->points[$i + 1];

        return [$lat1 + ($lat2 - $lat1) * $t, $lng1 + ($lng2 - $lng1) * $t];
    }

    /** The index of the first point at or after $alongM. */
    public function indexAt(float $alongM): int
    {
        return min(count($this->points) - 1, $this->locate($alongM)[0] + 1);
    }

    /**
     * How far a place is from the line between $fromM and $toM, and where along the line its
     * nearest point is. When the line passes the place more than once within $withinM (a road
     * out and back), the first pass counts.
     *
     * @return array{offset_m: float, along_m: float}
     */
    public function project(float $lat, float $lng, float $fromM = 0.0, ?float $toM = null, float $withinM = 0.0): array
    {
        $toM ??= $this->total;
        [$first] = $this->locate($fromM);
        $last = min(count($this->points) - 2, $this->locate($toM)[0]);
        $cosLat = cos($lat * M_PI / 180);
        $scale = self::EARTH_RADIUS_M * M_PI / 180;
        $best = ['offset_m' => INF, 'along_m' => $fromM];
        $pass = null;

        for ($i = $first; $i <= $last; $i++) {
            // Metres east and north of the place.
            $ax = ($this->points[$i][1] - $lng) * $cosLat * $scale;
            $ay = ($this->points[$i][0] - $lat) * $scale;
            $bx = ($this->points[$i + 1][1] - $lng) * $cosLat * $scale;
            $by = ($this->points[$i + 1][0] - $lat) * $scale;
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $lengthSq = $dx * $dx + $dy * $dy;
            $t = $lengthSq > 0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $lengthSq)) : 0.0;
            $offset = hypot($ax + $dx * $t, $ay + $dy * $t);
            $along = $this->along[$i] + ($this->along[$i + 1] - $this->along[$i]) * $t;

            if ($along < $fromM || $along > $toM) {
                continue;
            }

            if ($offset < $best['offset_m']) {
                $best = ['offset_m' => $offset, 'along_m' => $along];
            }

            // Out and back: the first run of segments within reach is the first pass. Its
            // nearest point wins over a later pass's, even a nearer one.
            if ($withinM > 0) {
                if ($offset <= $withinM) {
                    $pass = ($pass === null || $offset < $pass['offset_m']) ? ['offset_m' => $offset, 'along_m' => $along] : $pass;
                } elseif ($pass !== null) {
                    return $pass;
                }
            }
        }

        return $pass ?? $best;
    }

    /**
     * The line from $fromM to $toM cut into pieces about $pieceM long, each with its bounding
     * box grown by $paddingM: what a spatial query or a bounding-box API is asked about.
     *
     * @return list<array{from_m: float, to_m: float, box: array{0: float, 1: float, 2: float, 3: float}}> box is [minLng, minLat, maxLng, maxLat]
     */
    public function chunks(float $fromM, float $toM, float $pieceM, float $paddingM): array
    {
        $fromM = max(0.0, $fromM);
        $toM = min($this->total, $toM);
        $chunks = [];

        for ($start = $fromM; $start < $toM; $start += $pieceM) {
            $end = min($toM, $start + $pieceM);
            $points = [$this->pointAt($start), $this->pointAt($end)];
            [$i] = $this->locate($start);
            [$j] = $this->locate($end);

            for ($k = $i + 1; $k <= $j; $k++) {
                $points[] = $this->points[$k];
            }

            $lats = array_column($points, 0);
            $lngs = array_column($points, 1);
            $padLat = $paddingM / (self::EARTH_RADIUS_M * M_PI / 180);
            $padLng = $padLat / max(0.01, cos(max(array_map('abs', $lats)) * M_PI / 180));

            $chunks[] = [
                'from_m' => $start,
                'to_m' => $end,
                'box' => [min($lngs) - $padLng, min($lats) - $padLat, max($lngs) + $padLng, max($lats) + $padLat],
            ];
        }

        return $chunks;
    }

    /** @return array{0: int, 1: float} the segment holding $alongM, and how far into it (0..1) */
    private function locate(float $alongM): array
    {
        $alongM = max(0.0, min($this->total, $alongM));
        $low = 0;
        $high = count($this->along) - 2;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);

            if ($this->along[$mid] <= $alongM) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        $length = $this->along[$low + 1] - $this->along[$low];

        return [$low, $length > 0 ? ($alongM - $this->along[$low]) / $length : 0.0];
    }

    /**
     * Seconds from the start at each point: each maneuver's time spread over its stretch of
     * road by distance. Without maneuvers, the whole duration spread over the whole line.
     *
     * @return list<float>
     */
    private function timeline(array $maneuvers, ?float $durationS): array
    {
        $count = count($this->points);
        $rate = array_fill(0, $count - 1, null);

        foreach ($maneuvers as $maneuver) {
            $begin = max(0, min($count - 1, (int) ($maneuver['begin_shape_index'] ?? 0)));
            $end = max(0, min($count - 1, (int) ($maneuver['end_shape_index'] ?? 0)));
            $length = $this->along[$end] - $this->along[$begin];

            if ($end > $begin && $length > 0) {
                for ($i = $begin; $i < $end; $i++) {
                    $rate[$i] = (float) ($maneuver['time_s'] ?? 0) / $length;
                }
            }
        }

        $fallback = $durationS !== null && $this->total > 0 ? $durationS / $this->total : 0.0;
        $seconds = [0.0];

        for ($i = 0; $i < $count - 1; $i++) {
            $seconds[] = $seconds[$i] + ($rate[$i] ?? $fallback) * ($this->along[$i + 1] - $this->along[$i]);
        }

        return $seconds;
    }
}
