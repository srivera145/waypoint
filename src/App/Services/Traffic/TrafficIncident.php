<?php

namespace Keel\App\Services\Traffic;

/**
 * One incident a traffic provider reported: a closure, an accident, road works or a lane
 * restriction. delayS is the provider's own figure, or null when it gave none: Waypoint never
 * estimates one. road is the road the incident is on, when the provider says; crossStreets are
 * where it starts and ends ("UT-68/S Redwood Rd", "S 900 W").
 */
readonly class TrafficIncident
{
    public const CLOSURE = 'closure';
    public const ACCIDENT = 'accident';
    public const CONSTRUCTION = 'construction';
    public const LANE_RESTRICTION = 'lane_restriction';
    public const CATEGORIES = [self::CLOSURE, self::ACCIDENT, self::CONSTRUCTION, self::LANE_RESTRICTION];

    /**
     * @param list<array{0: float, 1: float}> $points [lat, lng]: one for a point, more for a stretch
     * @param list<string> $crossStreets
     */
    public function __construct(
        public string $id,
        public string $category,
        public string $description,
        public array $points,
        public ?int $delayS = null,
        public ?string $road = null,
        public string $source = 'TomTom',
        public array $crossStreets = [],
    ) {
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new \InvalidArgumentException('Unknown incident category: ' . $category);
        }
    }
}
