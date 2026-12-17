<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Routing\Polyline;
use PHPUnit\Framework\TestCase;

class RouteLineTest extends TestCase
{
    public function testTimeAlongTheRouteFollowsEachManeuversOwnTime(): void
    {
        $line = CorridorServiceTest::road(20);
        $half = $line->indexAt($line->total / 2);
        $last = count($line->points) - 1;
        // The first half takes 10 minutes, the second 30: a slow mountain road.
        $timed = new RouteLine($line->points, [
            ['begin_shape_index' => 0, 'end_shape_index' => $half, 'time_s' => 600],
            ['begin_shape_index' => $half, 'end_shape_index' => $last, 'time_s' => 1800],
            ['begin_shape_index' => $last, 'end_shape_index' => $last, 'time_s' => 0],
        ]);

        $quarter = $timed->along[$half] / 2;
        self::assertEqualsWithDelta(300, $timed->timeAt($quarter), 1.0);
        self::assertEqualsWithDelta(600, $timed->timeAt($timed->along[$half]), 0.5);
        self::assertEqualsWithDelta(2400, $timed->timeAt($timed->total), 0.5);
    }

    public function testWithoutManeuversTheDurationIsSpreadByDistance(): void
    {
        $line = CorridorServiceTest::road(60);

        self::assertEqualsWithDelta(1800, $line->timeAt($line->total / 2), 1.0);
    }

    public function testDistancesMatchTheBrowsersEngine(): void
    {
        // nav-engine.js distanceBetween uses the same radius; one degree of latitude:
        self::assertEqualsWithDelta(111194.9, RouteLine::distance([40.0, -111.0], [41.0, -111.0]), 0.5);
    }

    public function testChunksCoverTheStretchAndArePadded(): void
    {
        $line = CorridorServiceTest::road(30);
        $chunks = $line->chunks(5 * CorridorServiceTest::MILE, 25 * CorridorServiceTest::MILE, 8000, 800);

        self::assertEqualsWithDelta(5 * CorridorServiceTest::MILE, $chunks[0]['from_m'], 0.01);
        self::assertEqualsWithDelta(25 * CorridorServiceTest::MILE, end($chunks)['to_m'], 0.01);

        foreach ($chunks as $chunk) {
            [$minLng, $minLat, $maxLng, $maxLat] = $chunk['box'];
            [, $lng] = $line->pointAt(($chunk['from_m'] + $chunk['to_m']) / 2);
            self::assertTrue($lng > $minLng && $lng < $maxLng);
            // 800 m either side of a road on latitude 40.
            self::assertEqualsWithDelta(1600 / 111194.9, $maxLat - $minLat, 0.0001);
        }
    }

    public function testFromARouteDecodesItsPolyline(): void
    {
        $line = RouteLine::fromRoute(['polyline' => Polyline::encode([[40.0, -112.0], [40.0, -111.9]]), 'duration_s' => 600]);

        self::assertCount(2, $line->points);
        self::assertEqualsWithDelta(300, $line->timeAt($line->total / 2), 0.5);
    }
}
