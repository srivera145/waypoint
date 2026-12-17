<?php

namespace Keel\App\Services\Weather;

/** A point on the route to forecast for, and when the vehicle is expected there. */
readonly class WeatherSample
{
    public function __construct(
        public float $alongM,
        public float $lat,
        public float $lng,
        public \DateTimeImmutable $eta,
    ) {
    }
}
