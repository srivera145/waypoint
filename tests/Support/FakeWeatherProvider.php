<?php

declare(strict_types=1);

namespace Tests\Support;

use Keel\App\Services\Weather\WeatherEvent;
use Keel\App\Services\Weather\WeatherProvider;
use Keel\App\Services\Weather\WeatherReport;

/** Canned weather events, or an outage. Records the samples it was asked about. */
class FakeWeatherProvider implements WeatherProvider
{
    /** @var list<list<\Keel\App\Services\Weather\WeatherSample>> */
    public array $calls = [];

    /** @param list<WeatherEvent> $events */
    public function __construct(private array $events = [], private bool $down = false)
    {
    }

    public static function down(): self
    {
        return new self([], true);
    }

    public function name(): string
    {
        return 'fake';
    }

    public function forecast(array $samples, string $vehicleType, string $unitSystem, float $deadline): WeatherReport
    {
        $this->calls[] = $samples;

        return $this->down ? WeatherReport::unavailable() : new WeatherReport(true, true, $this->events);
    }
}
