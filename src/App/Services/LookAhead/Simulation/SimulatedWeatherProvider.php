<?php

namespace Keel\App\Services\LookAhead\Simulation;

use Keel\App\Services\Weather\WeatherEvent;
use Keel\App\Services\Weather\WeatherProvider;
use Keel\App\Services\Weather\WeatherReport;

/**
 * Development only: the real forecast, plus the heavy rain the simulator injected. The
 * injected event is placed by its point; Look Ahead measures where that is on the route.
 */
class SimulatedWeatherProvider implements WeatherProvider
{
    /** @param list<array> $injections LookAheadSimulation entries */
    public function __construct(private WeatherProvider $inner, private array $injections)
    {
    }

    public function name(): string
    {
        return 'simulated+' . $this->inner->name();
    }

    public function forecast(array $samples, string $vehicleType, string $unitSystem, float $deadline): WeatherReport
    {
        $real = $this->inner->forecast($samples, $vehicleType, $unitSystem, $deadline);
        $events = $real->events;

        foreach ($this->injections as $injection) {
            if ($injection['kind'] !== LookAheadSimulation::WEATHER) {
                continue;
            }

            $events[] = new WeatherEvent(
                id: $injection['id'],
                type: 'precipitation',
                title: 'Heavy rain',
                detail: '90% chance (simulated).',
                severity: 'warning',
                lat: $injection['lat'],
                lng: $injection['lng'],
                alongM: null,
                spoken: 'Heavy rain expected',
                source: 'Simulator',
            );
        }

        return new WeatherReport(true, $real->available || !$real->enabled, $events);
    }
}
