<?php

namespace Keel\App\Services\LookAhead\Simulation;

use Keel\App\Services\LookAhead\RouteLine;

/**
 * The simulator's injected Look Ahead events for one drive (development only). Each is placed
 * on the drive's current route a set distance past where the car is, worked out here from the
 * progress the browser sends: the browser never sends a position for this either.
 */
class LookAheadSimulation
{
    public const INCIDENT = 'incident';
    public const WEATHER = 'weather';
    public const FUEL_GAP = 'fuel_gap';
    public const KINDS = [self::INCIDENT, self::WEATHER, self::FUEL_GAP];

    private const MILE = RouteLine::METRES_PER_MILE;

    /** Where each kind goes, in miles past the car. */
    public const AHEAD_MI = [self::INCIDENT => 20, self::WEATHER => 45, self::FUEL_GAP => 4];

    /** The injected fuel gap's length. */
    public const FUEL_GAP_MI = 70;

    /**
     * One injection of $kind, replacing an earlier one of the same kind.
     *
     * @param list<array> $existing
     * @return list<array>
     */
    public static function inject(array $existing, string $kind, RouteLine $line, float $progressM): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown injection: ' . $kind);
        }

        $at = min($line->total - 50, $progressM + self::AHEAD_MI[$kind] * self::MILE);
        [$lat, $lng] = $line->pointAt($at);
        $id = 'sim:' . $kind . ':' . bin2hex(random_bytes(4));
        $injection = ['kind' => $kind, 'id' => $id, 'lat' => round($lat, 6), 'lng' => round($lng, 6)];

        if ($kind === self::FUEL_GAP) {
            $stretch = [];

            for ($m = $at + 0.2 * self::MILE; $m <= min($line->total, $at + self::FUEL_GAP_MI * self::MILE); $m += 1000) {
                [$pointLat, $pointLng] = $line->pointAt($m);
                $stretch[] = [round($pointLat, 5), round($pointLng, 5)];
            }

            $injection += ['stop' => [round($lat, 6), round($lng, 6)], 'stretch' => $stretch];
        }

        $kept = array_values(array_filter($existing, static fn (array $other): bool => ($other['kind'] ?? null) !== $kind));
        $kept[] = $injection;

        return $kept;
    }
}
