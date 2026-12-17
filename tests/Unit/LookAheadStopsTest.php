<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\LookAhead\TravelCenters;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;
use Tests\Support\RestAreaFakes;

/**
 * Look Ahead's truck stops by brand with exit numbers, OpenStreetMap's reported construction,
 * and the short labels the driving view's Up Next strip shows.
 */
class LookAheadStopsTest extends TestCase
{
    private const MILE = RouteLine::METRES_PER_MILE;

    private static function service(FakePlaceSource $places): LookAheadService
    {
        return new LookAheadService(new CorridorService($places), new FakeWeatherProvider([]), new FakeTrafficProvider([]), static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-13T18:00:00Z'), restAreas: RestAreaFakes::servingAll($places));
    }

    private static function items(FakePlaceSource $places, string $vehicle = 'rv', float $miles = 150): array
    {
        $result = self::service($places)->build(CorridorServiceTest::road($miles), 0.0, LookAheadServiceTest::context(['vehicle_type' => $vehicle]));

        return array_values(array_filter($result['items'], static fn (array $item): bool => !in_array($item['kind'], ['fuel_gap', 'rest_gap', 'destination'], true)));
    }

    /** Metres north of the road as a latitude. */
    private static function north(float $metres): float
    {
        return CorridorServiceTest::latOff($metres / self::MILE);
    }

    public function testAChainFuelStationIsATruckStopByBrandWithItsExit(): void
    {
        $places = (new FakePlaceSource())
            ->add('junction', self::north(5), CorridorServiceTest::lngAt(19.7), ['highway' => 'motorway_junction', 'ref' => '155'])
            ->add('fuel', self::north(250), CorridorServiceTest::lngAt(20), ['brand' => 'Love\'s'], 'Love\'s Travel Stop');

        [$stop] = self::items($places, 'car');

        self::assertSame('truck_stop', $stop['kind']);
        self::assertSame('Love\'s', $stop['brand']);
        self::assertSame('155', $stop['exit']);
        self::assertSame('Love\'s · Exit 155', $stop['label']);
        self::assertSame('Love\'s Travel Stop', $stop['spoken']);
        self::assertStringStartsWith('Exit 155 · ', $stop['detail']);
    }

    public function testTheExitIsTheNumberedJunctionJustBeforeTheStopAndOnlyThat(): void
    {
        // A junction four miles back is another exit; one just past the stop is its own ramp.
        $farBehind = (new FakePlaceSource())
            ->add('junction', self::north(0), CorridorServiceTest::lngAt(16), ['highway' => 'motorway_junction', 'ref' => '151'])
            ->add('fuel', self::north(300), CorridorServiceTest::lngAt(20), ['brand' => 'Pilot'], 'Pilot Travel Center');
        self::assertArrayNotHasKey('exit', self::items($farBehind)[0]);

        $justAfter = (new FakePlaceSource())
            ->add('junction', self::north(0), CorridorServiceTest::lngAt(20.3), ['highway' => 'motorway_junction', 'ref' => '12A;12B'])
            ->add('fuel', self::north(300), CorridorServiceTest::lngAt(20), ['brand' => 'Pilot'], 'Pilot Travel Center');
        self::assertSame('12A', self::items($justAfter)[0]['exit']);

        // Before wins over after when both are near.
        $both = (new FakePlaceSource())
            ->add('junction', self::north(0), CorridorServiceTest::lngAt(20.2), ['highway' => 'motorway_junction', 'ref' => '21'])
            ->add('junction', self::north(0), CorridorServiceTest::lngAt(19.6), ['highway' => 'motorway_junction', 'ref' => '20'])
            ->add('fuel', self::north(300), CorridorServiceTest::lngAt(20), ['brand' => 'Pilot'], 'Pilot Travel Center');
        self::assertSame('20', self::items($both)[0]['exit']);
    }

    public function testAStopOnTheRoadItselfHasNoExit(): void
    {
        $places = (new FakePlaceSource())
            ->add('junction', self::north(0), CorridorServiceTest::lngAt(19.8), ['highway' => 'motorway_junction', 'ref' => '40'])
            ->add('fuel', self::north(20), CorridorServiceTest::lngAt(20), ['brand' => 'Love\'s'], 'Love\'s');

        $stop = self::items($places)[0];

        self::assertArrayNotHasKey('exit', $stop);
        self::assertSame('Love\'s', $stop['label']);
    }

    public function testTheSameStopMappedAsSeveralObjectsIsOneItem(): void
    {
        $places = (new FakePlaceSource())
            ->add('fuel', self::north(250), CorridorServiceTest::lngAt(30), ['brand' => 'Love\'s'], 'Love\'s Travel Stop')
            // Its truck lanes, unnamed, and its car side under the same brand.
            ->add('truck_stop', self::north(300), CorridorServiceTest::lngAt(30.05), ['amenity' => 'fuel', 'hgv' => 'yes'])
            ->add('fuel', self::north(200), CorridorServiceTest::lngAt(30.02), ['brand' => 'Love\'s'], 'Love\'s')
            // Services carrying the chain's name are the stop again.
            ->add('rest_area', self::north(250), CorridorServiceTest::lngAt(30.01), ['highway' => 'services', 'brand' => 'Love\'s'], 'Love\'s');

        $items = self::items($places);

        self::assertCount(1, $items, json_encode(array_column($items, 'label')));
        self::assertSame('Love\'s', $items[0]['brand']);
    }

    public function testLabelsAreOneToThreeWords(): void
    {
        $places = (new FakePlaceSource())
            ->add('fuel', self::north(100), CorridorServiceTest::lngAt(10), ['brand' => 'Shell'], 'Shell')
            ->add('truck_stop', self::north(100), CorridorServiceTest::lngAt(40), ['amenity' => 'fuel', 'hgv' => 'yes'], 'Tiger Truck Stop')
            ->add('truck_stop', self::north(100), CorridorServiceTest::lngAt(60), ['amenity' => 'fuel', 'hgv' => 'yes'], 'Big Al\'s Diesel and Truck Wash and Travel Plaza')
            ->add('rest_area', self::north(100), CorridorServiceTest::lngAt(80), ['highway' => 'rest_area'], 'Chambers County Eastbound Rest Area')
            ->add('campground', self::north(500), CorridorServiceTest::lngAt(90), ['tourism' => 'camp_site'], 'Lake Charles KOA');

        self::assertSame(['Shell', 'Tiger Truck Stop', 'Truck stop', 'Rest area', 'Campground'], array_column(self::items($places), 'label'));
    }

    public function testLargeVehicleAccessIsLikelyOnlyAtTruckStopChains(): void
    {
        $places = (new FakePlaceSource())
            ->add('fuel', self::north(200), CorridorServiceTest::lngAt(10), ['brand' => 'Love\'s'], 'Love\'s')
            ->add('fuel', self::north(200), CorridorServiceTest::lngAt(40), ['brand' => 'Buc-ee\'s'], 'Buc-ee\'s');

        [$loves, $bucees] = self::items($places, 'rv');

        self::assertStringContainsString('Large-vehicle access likely', $loves['detail']);
        self::assertSame('truck_stop', $bucees['kind']);
        self::assertStringContainsString('Large-vehicle access unverified', $bucees['detail']);
    }

    public function testOsmConstructionBesideTheRouteIsReportedAsPossiblyOutdated(): void
    {
        $line = [];
        foreach ([30.0, 30.2, 30.4, 30.6, 30.8, 31.0] as $mile) {
            $line[] = [self::north(25), CorridorServiceTest::lngAt($mile)];
        }

        $places = (new FakePlaceSource())->add('construction', $line[2][0], $line[2][1], ['highway' => 'construction', 'construction' => 'motorway', '_line' => $line], 'I-10 widening');
        [$work] = self::items($places);

        self::assertSame('osm_construction', $work['kind']);
        self::assertSame('Reported construction', $work['title']);
        self::assertSame('Reported construction', $work['label']);
        self::assertSame('Reported construction', $work['spoken']);
        self::assertSame('notice', $work['severity']);
        self::assertStringContainsString('may be outdated', $work['detail']);
        self::assertStringContainsString('I-10 widening', $work['detail']);
        self::assertEqualsWithDelta(30 * self::MILE, $work['along_m'], 0.05 * self::MILE);
        self::assertEqualsWithDelta(1 * self::MILE, $work['length_m'], 0.05 * self::MILE);
    }

    public function testConstructionThatOnlyCrossesTheRouteIsLeftOut(): void
    {
        $lng = CorridorServiceTest::lngAt(40);
        $line = [[self::north(-400), $lng], [self::north(0), $lng], [self::north(400), $lng]];
        $places = (new FakePlaceSource())->add('construction', $line[1][0], $lng, ['highway' => 'construction', 'construction' => 'primary', '_line' => $line]);

        self::assertSame([], self::items($places));
    }

    public function testTheRoutesOwnRoadTaggedUnderConstructionCounts(): void
    {
        $point = [self::north(3), CorridorServiceTest::lngAt(50)];
        $places = (new FakePlaceSource())
            ->add('construction', $point[0], $point[1], ['highway' => 'motorway', 'construction' => 'minor', '_line' => [$point]])
            // Overlapping work is one item.
            ->add('construction', $point[0], CorridorServiceTest::lngAt(50.3), ['highway' => 'motorway', 'construction' => 'minor', '_line' => [[$point[0], CorridorServiceTest::lngAt(50.3)]]]);

        $items = self::items($places);

        self::assertCount(1, $items);
        self::assertSame('osm_construction', $items[0]['kind']);
    }

    public function testTravelCenterChains(): void
    {
        $chain = static fn (?string $brand, ?string $name = null, array $tags = []): ?string => TravelCenters::chain(['brand' => $brand, 'name' => $name, 'tags' => $tags])['label'] ?? null;

        self::assertSame('Love\'s', $chain('Love’s'));
        self::assertSame('Love\'s', $chain(null, 'Love\'s Travel Stop #512'));
        self::assertSame('Pilot', $chain('Pilot'));
        self::assertSame('Flying J', $chain('Pilot Flying J'));
        self::assertSame('Flying J', $chain('Flying J'));
        self::assertSame('TA', $chain('TravelCenters of America'));
        self::assertSame('TA', $chain('TA Express'));
        self::assertSame('Petro', $chain('Petro Stopping Centers'));
        self::assertNull($chain('Petro-Canada'));
        self::assertNull($chain('Petro Canada'));
        self::assertSame('Buc-ee\'s', $chain('Buc-ee\'s'));
        self::assertFalse(TravelCenters::chain(['brand' => 'Buc-ee\'s'])['truck']);
        self::assertNull($chain('Shell', 'Shell'));
        self::assertTrue(TravelCenters::namedAsTruckStop(['name' => 'Tiger Truck Stop']));
        self::assertTrue(TravelCenters::namedAsTruckStop(['name' => 'Longhorn Travel Plaza']));
        self::assertFalse(TravelCenters::namedAsTruckStop(['name' => 'Circle K']));
    }
}
