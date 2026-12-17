<?php

namespace Keel\App\Services\Traffic;

/** Traffic incidents in bounding boxes. Never throws. */
interface TrafficProvider
{
    public function name(): string;

    /** False when it is not set up (no API key): Look Ahead then shows nothing for traffic. */
    public function enabled(): bool;

    /**
     * Whether its data may be used during turn-by-turn navigation, not just route planning.
     * A provider's licence can rule that out (see docs/look-ahead.md on TomTom).
     */
    public function allowedInNavigation(): bool;

    /**
     * Starts fetching the boxes without waiting, so the answers come in while other work (the
     * weather) runs. incidents() for the same boxes then only waits for what is still out. A
     * provider with nothing to start early may do nothing here.
     *
     * @param list<array{0: float, 1: float, 2: float, 3: float}> $boxes [minLng, minLat, maxLng, maxLat]
     */
    public function prefetch(array $boxes, int $userId, string $language, float $deadline): void;

    /**
     * @param list<array{0: float, 1: float, 2: float, 3: float}> $boxes [minLng, minLat, maxLng, maxLat]
     * @param int $userId whose request this is: a provider whose terms allow caching only per
     *        client keeps its cache per user
     * @param float $deadline microtime(true) by which to give up: traffic's own budget
     */
    public function incidents(array $boxes, int $userId, string $language, float $deadline): TrafficReport;
}
