<?php

namespace Keel\App\Services\LookAhead\Simulation;

use Keel\App\Services\Traffic\TrafficIncident;
use Keel\App\Services\Traffic\TrafficProvider;
use Keel\App\Services\Traffic\TrafficReport;

/**
 * Development only (LookAheadProviders picks it when LOOKAHEAD_SIMULATION is on): the real
 * provider's incidents, plus the closures the simulator injected into this drive.
 */
class SimulatedTrafficProvider implements TrafficProvider
{
    /** @param list<array> $injections LookAheadSimulation entries */
    public function __construct(private TrafficProvider $inner, private array $injections)
    {
    }

    public function name(): string
    {
        return 'simulated+' . $this->inner->name();
    }

    public function enabled(): bool
    {
        return true;
    }

    public function allowedInNavigation(): bool
    {
        return true;
    }

    public function prefetch(array $boxes, int $userId, string $language, float $deadline): void
    {
        if ($this->inner->enabled() && $this->inner->allowedInNavigation()) {
            $this->inner->prefetch($boxes, $userId, $language, $deadline);
        }
    }

    public function incidents(array $boxes, int $userId, string $language, float $deadline): TrafficReport
    {
        $real = $this->inner->enabled() && $this->inner->allowedInNavigation()
            ? $this->inner->incidents($boxes, $userId, $language, $deadline)
            : new TrafficReport(true, true);
        $incidents = $real->incidents;

        foreach ($this->injections as $injection) {
            if ($injection['kind'] !== LookAheadSimulation::INCIDENT || !self::inAnyBox($injection['lat'], $injection['lng'], $boxes)) {
                continue;
            }

            $incidents[] = new TrafficIncident(
                id: $injection['id'],
                category: TrafficIncident::CLOSURE,
                description: 'Road closed (simulated)',
                points: [[$injection['lat'], $injection['lng']]],
                delayS: null,
                road: null,
                source: 'Simulator',
            );
        }

        return new TrafficReport(true, $real->available, $incidents, $real->attribution);
    }

    private static function inAnyBox(float $lat, float $lng, array $boxes): bool
    {
        foreach ($boxes as [$minLng, $minLat, $maxLng, $maxLat]) {
            if ($lng >= $minLng && $lng <= $maxLng && $lat >= $minLat && $lat <= $maxLat) {
                return true;
            }
        }

        return false;
    }
}
