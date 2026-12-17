<?php

namespace Keel\App\Services\Weather;

/**
 * What a provider found along a route. available false means part or all of the forecast
 * could not be fetched (a timeout, an outage): the events are whatever did come back, and the
 * driver is told some information is missing. It never fails routing.
 */
readonly class WeatherReport
{
    /** @param list<WeatherEvent> $events */
    public function __construct(
        public bool $enabled,
        public bool $available,
        public array $events = [],
    ) {
    }

    public static function disabled(): self
    {
        return new self(false, true);
    }

    public static function unavailable(): self
    {
        return new self(true, false);
    }
}
