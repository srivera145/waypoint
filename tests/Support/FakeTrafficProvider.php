<?php

declare(strict_types=1);

namespace Tests\Support;

use Keel\App\Services\Traffic\TrafficIncident;
use Keel\App\Services\Traffic\TrafficProvider;
use Keel\App\Services\Traffic\TrafficReport;

/** Canned incidents, answered for any box that holds one of their points. */
class FakeTrafficProvider implements TrafficProvider
{
    public int $calls = 0;

    /** @param list<TrafficIncident> $incidents */
    public function __construct(private array $incidents = [], private bool $navigation = true)
    {
    }

    public function name(): string
    {
        return 'fake';
    }

    public function enabled(): bool
    {
        return true;
    }

    public function allowedInNavigation(): bool
    {
        return $this->navigation;
    }

    /** @var list<array{boxes: list<array>, deadline: float}> */
    public array $prefetched = [];

    /** @var list<float> the deadline each incidents() call was given */
    public array $deadlines = [];

    public function prefetch(array $boxes, int $userId, string $language, float $deadline): void
    {
        $this->prefetched[] = ['boxes' => $boxes, 'deadline' => $deadline];
    }

    public function incidents(array $boxes, int $userId, string $language, float $deadline): TrafficReport
    {
        $this->calls++;
        $this->deadlines[] = $deadline;
        $found = array_filter($this->incidents, static function (TrafficIncident $incident) use ($boxes): bool {
            foreach ($boxes as [$minLng, $minLat, $maxLng, $maxLat]) {
                foreach ($incident->points as [$lat, $lng]) {
                    if ($lng >= $minLng && $lng <= $maxLng && $lat >= $minLat && $lat <= $maxLat) {
                        return true;
                    }
                }
            }

            return false;
        });

        return new TrafficReport(true, true, array_values($found), 'Traffic incidents © Fake');
    }
}
