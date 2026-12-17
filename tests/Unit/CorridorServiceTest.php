<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;

/**
 * A straight road due east along latitude 40, 120 miles long. Places are put a known distance
 * north of a known mile, so every expected figure can be worked out by hand.
 */
class CorridorServiceTest extends TestCase
{
    public const MILE = RouteLine::METRES_PER_MILE;
    private const LAT = 40.0;
    private const START_LNG = -112.0;

    public static function road(float $miles = 120): RouteLine
    {
        $points = [];
        $end = self::lngAt($miles);

        for ($lng = self::START_LNG; $lng < $end; $lng += 0.01) {
            $points[] = [self::LAT, $lng];
        }

        $points[] = [self::LAT, $end];

        // 60 mph throughout.
        return new RouteLine($points, [], $miles * 60);
    }

    /** The longitude $miles east of the start. */
    public static function lngAt(float $miles): float
    {
        return self::START_LNG + $miles * self::MILE / (RouteLine::EARTH_RADIUS_M * M_PI / 180 * cos(deg2rad(self::LAT)));
    }

    /** The latitude $miles north of the road. */
    public static function latOff(float $miles): float
    {
        return self::LAT + $miles * self::MILE / (RouteLine::EARTH_RADIUS_M * M_PI / 180);
    }

    public function testFuelCountsWithinHalfAMileOfTheRouteAndNotBeyond(): void
    {
        $source = (new FakePlaceSource())
            ->add('fuel', self::latOff(0.4), self::lngAt(10), [], 'Near')
            ->add('fuel', self::latOff(0.6), self::lngAt(12), [], 'Too far')
            ->add('fuel', self::latOff(-0.45), self::lngAt(14), [], 'South side');

        $found = (new CorridorService($source))->places(self::road(), 0, 50 * self::MILE, ['fuel']);

        self::assertSame(['Near', 'South side'], array_map(static fn (array $hit): string => $hit['place']['name'], $found));
        self::assertEqualsWithDelta(0.4 * self::MILE, $found[0]['offset_m'], 2.0);
        self::assertEqualsWithDelta(10 * self::MILE, $found[0]['along_m'], 5.0);
    }

    public function testCampgroundsCountWithinTwoMiles(): void
    {
        $source = (new FakePlaceSource())
            ->add('campground', self::latOff(1.8), self::lngAt(20), [], 'In')
            ->add('campground', self::latOff(2.2), self::lngAt(22), [], 'Out')
            ->add('fuel', self::latOff(1.0), self::lngAt(24), [], 'Fuel a mile off');

        $found = (new CorridorService($source))->places(self::road(), 0, 50 * self::MILE, ['campground', 'fuel']);

        self::assertSame(['In'], array_map(static fn (array $hit): string => $hit['place']['name'], $found));
    }

    public function testResultsAreOrderedByDistanceAlongTheRoute(): void
    {
        $source = (new FakePlaceSource())
            ->add('food', self::latOff(0.1), self::lngAt(30), [], 'Thirty')
            ->add('fuel', self::latOff(0.2), self::lngAt(5), [], 'Five')
            ->add('rest_area', self::latOff(-0.1), self::lngAt(18), [], 'Eighteen')
            ->add('campground', self::latOff(1.5), self::lngAt(41), [], 'Forty-one');

        $found = (new CorridorService($source))->places(self::road(), 0, 100 * self::MILE, ['food', 'fuel', 'rest_area', 'campground']);

        self::assertSame(['Five', 'Eighteen', 'Thirty', 'Forty-one'], array_map(static fn (array $hit): string => $hit['place']['name'], $found));
        $alongs = array_column($found, 'along_m');
        $sorted = $alongs;
        sort($sorted);
        self::assertSame($sorted, $alongs);
    }

    public function testOnlyPlacesBetweenTheStartAndEndDistancesAreReturned(): void
    {
        $source = (new FakePlaceSource())
            ->add('fuel', self::LAT, self::lngAt(3), [], 'Behind')
            ->add('fuel', self::LAT, self::lngAt(30), [], 'Ahead')
            ->add('fuel', self::LAT, self::lngAt(80), [], 'Past the window');

        $found = (new CorridorService($source))->places(self::road(), 10 * self::MILE, 60 * self::MILE, ['fuel']);

        self::assertSame(['Ahead'], array_map(static fn (array $hit): string => $hit['place']['name'], $found));
    }

    public function testASeventyMileStretchWithNoFuelIsOneFuelGap(): void
    {
        $source = new FakePlaceSource();

        foreach ([2, 5, 75, 80, 95, 110] as $mile) {
            $source->add('fuel', self::latOff(0.1), self::lngAt($mile), [], "Mile {$mile}");
        }

        $road = self::road();
        $fuel = (new CorridorService($source))->places($road, 0, $road->total, ['fuel', 'truck_stop']);
        $gaps = CorridorService::fuelGaps($fuel, 0, 100 * self::MILE, $road->total, $road->total);

        self::assertCount(1, $gaps);
        self::assertSame('Mile 5', $gaps[0]['last_stop']['place']['name']);
        self::assertEqualsWithDelta(70 * self::MILE, $gaps[0]['length_m'], 20.0);

        // And Look Ahead turns it into one item, said the way the spec words it.
        $result = (new LookAheadService(new \Keel\App\Services\LookAhead\CorridorService($source), new FakeWeatherProvider(), new FakeTrafficProvider()))
            ->build($road, 0.0, LookAheadServiceTest::context());
        $gapItems = array_values(array_filter($result['items'], static fn (array $item): bool => $item['kind'] === 'fuel_gap'));

        self::assertCount(1, $gapItems);
        self::assertSame('Last fuel for 70 mi', $gapItems[0]['title']);
        self::assertSame('Last fuel for 70 miles', $gapItems[0]['spoken']);
        self::assertEqualsWithDelta(5 * self::MILE, $gapItems[0]['distance_ahead_m'], 20.0);
    }

    public function testNoGapWhenFuelIsNeverSixtyMilesApart(): void
    {
        $source = new FakePlaceSource();

        foreach ([1, 50, 100, 119] as $mile) {
            $source->add('fuel', self::LAT, self::lngAt($mile));
        }

        $road = self::road();
        $fuel = (new CorridorService($source))->places($road, 0, $road->total, ['fuel']);

        self::assertSame([], CorridorService::fuelGaps($fuel, 0, 100 * self::MILE, $road->total, $road->total));
    }

    public function testAGapToTheDestinationAndOneFromTheStart(): void
    {
        $source = (new FakePlaceSource())->add('fuel', self::LAT, self::lngAt(65), [], 'Only one');
        $road = self::road(130);
        $fuel = (new CorridorService($source))->places($road, 0, $road->total, ['fuel']);
        $gaps = CorridorService::fuelGaps($fuel, 0, 100 * self::MILE, $road->total, $road->total);

        self::assertCount(2, $gaps);
        self::assertNull($gaps[0]['last_stop']);
        self::assertEqualsWithDelta(65 * self::MILE, $gaps[0]['length_m'], 20.0);
        self::assertTrue($gaps[1]['to_destination']);
        self::assertEqualsWithDelta(65 * self::MILE, $gaps[1]['length_m'], 20.0);
    }

    public function testATruckStopWithoutFuelDoesNotCloseAGap(): void
    {
        $source = (new FakePlaceSource())
            ->add('fuel', self::LAT, self::lngAt(2))
            ->add('truck_stop', self::LAT, self::lngAt(40), ['highway' => 'services', 'hgv' => 'yes'])
            ->add('truck_stop', self::LAT, self::lngAt(90), ['amenity' => 'fuel', 'hgv' => 'yes']);
        $road = self::road();
        $fuel = (new CorridorService($source))->places($road, 0, $road->total, ['fuel', 'truck_stop']);
        $gaps = CorridorService::fuelGaps($fuel, 0, 100 * self::MILE, $road->total, $road->total);

        self::assertCount(1, $gaps);
        self::assertEqualsWithDelta(88 * self::MILE, $gaps[0]['length_m'], 20.0);
    }

    public function testOnARoadOutAndBackAPlaceIsWhereTheRoutePassesItFirst(): void
    {
        $points = [];
        for ($lng = self::START_LNG; $lng <= self::lngAt(10); $lng += 0.01) {
            $points[] = [self::LAT, $lng];
        }
        // Back again, 30 m to the south.
        foreach (array_reverse($points) as [$lat, $lng]) {
            $points[] = [$lat - 0.00027, $lng];
        }

        $line = new RouteLine($points, [], 1200);
        $source = (new FakePlaceSource())->add('fuel', self::latOff(-0.05), self::lngAt(3), [], 'Mile 3');
        $found = (new CorridorService($source))->places($line, 0, $line->total, ['fuel']);

        self::assertCount(1, $found);
        self::assertEqualsWithDelta(3 * self::MILE, $found[0]['along_m'], 50.0);
    }
}
