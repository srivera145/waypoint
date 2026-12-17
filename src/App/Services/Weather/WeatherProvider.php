<?php

namespace Keel\App\Services\Weather;

/** Weather along a route at the times the vehicle will be there. Never throws. */
interface WeatherProvider
{
    public function name(): string;

    /**
     * @param list<WeatherSample> $samples in route order
     * @param string $vehicleType VehicleType key: high-wind events are only for large vehicles
     * @param float $deadline microtime(true) by which to give up and report what is missing
     */
    public function forecast(array $samples, string $vehicleType, string $unitSystem, float $deadline): WeatherReport;
}
