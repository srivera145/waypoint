<?php

namespace Keel\App\Services\Weather;

/**
 * Something about the weather worth telling a driver, at a place on the route.
 *
 * type is precipitation, visibility, wind or alert. alongM is null when the provider did not
 * place it on the route (Look Ahead then measures it from lat/lng). spoken is what the voice
 * says before "in about 40 miles", or null for an event that is shown but never spoken.
 */
readonly class WeatherEvent
{
    public const SEVERITIES = ['info', 'notice', 'warning'];

    public function __construct(
        public string $id,
        public string $type,
        public string $title,
        public string $detail,
        public string $severity,
        public float $lat,
        public float $lng,
        public ?float $alongM,
        public ?string $spoken = null,
        public string $source = 'National Weather Service',
    ) {
        if (!in_array($severity, self::SEVERITIES, true)) {
            throw new \InvalidArgumentException('Unknown severity: ' . $severity);
        }
    }
}
