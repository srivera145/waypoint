<?php

namespace Keel\App\Services\Routing;

/**
 * One route as a provider returned it. Every field comes from the provider's response; the
 * flags are whatever its map data says, so has_toll false means "no toll road in the data".
 */
readonly class RouteResult
{
    /**
     * @param string $polyline the whole route, encoded at precision 6
     * @param list<string> $warnings provider notes about this route, shown to the user
     * @param list<string> $violations hard restrictions the provider says this route breaks for
     *        the vehicle (a commercial truck API reports these). A route with any is impassable
     *        and is never returned to the user. Valhalla enforces its restrictions while
     *        routing instead, so its routes always have none.
     * @param list<Maneuver> $maneuvers turn-by-turn instructions, in order; empty when the
     *        provider was not asked for them
     */
    public function __construct(
        public string $polyline,
        public float $distanceM,
        public float $durationS,
        public bool $hasToll = false,
        public bool $hasHighway = false,
        public bool $hasFerry = false,
        public bool $hasTimeRestrictions = false,
        public array $warnings = [],
        public array $violations = [],
        public array $maneuvers = [],
    ) {
    }

    public function toArray(): array
    {
        $data = get_object_vars($this);
        $data['maneuvers'] = array_map(static fn (Maneuver $maneuver): array => $maneuver->toArray(), $this->maneuvers);

        return $data;
    }

    public static function fromArray(array $data): self
    {
        return new self(
            polyline: (string) $data['polyline'],
            distanceM: (float) $data['distanceM'],
            durationS: (float) $data['durationS'],
            hasToll: (bool) ($data['hasToll'] ?? false),
            hasHighway: (bool) ($data['hasHighway'] ?? false),
            hasFerry: (bool) ($data['hasFerry'] ?? false),
            hasTimeRestrictions: (bool) ($data['hasTimeRestrictions'] ?? false),
            warnings: array_values(array_map('strval', $data['warnings'] ?? [])),
            violations: array_values(array_map('strval', $data['violations'] ?? [])),
            maneuvers: array_values(array_map(static fn (array $maneuver): Maneuver => Maneuver::fromArray($maneuver), array_filter((array) ($data['maneuvers'] ?? []), 'is_array'))),
        );
    }
}
