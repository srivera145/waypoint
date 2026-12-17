<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Models\RestAreaCheck;
use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\RestAreas\RestAreaDirections;
use Keel\App\Services\RestAreas\RestAreaService;
use Keel\App\Services\Routing\RoutingException;
use Keel\App\Services\Routing\ValhallaProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeRoutingProvider;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;
use Tests\Support\RestAreaFakes;

/**
 * Rest areas for the direction of travel only (RestAreaDirections, RestAreaService), on
 * CorridorServiceTest's straight road heading east. The routing engine is a fake: it answers
 * with a path straight in and on (serves), one that turns around at the next exit (the other
 * carriageway), or none.
 */
class RestAreaTest extends TestCase
{
    private const MILE = RouteLine::METRES_PER_MILE;

    /** Metres north of the road as a latitude. */
    private static function north(float $metres): float
    {
        return CorridorServiceTest::latOff($metres / self::MILE);
    }

    /** A routing answer by rest area name: 'serves', 'other' or 'none'. */
    private static function byName(array $answers): \Closure
    {
        return static function (array $request) use ($answers): ?array {
            foreach ($answers as [$lat, $answer]) {
                if (abs($request['via']['lat'] - $lat) < 1e-6) {
                    return match ($answer) {
                        'serves' => RestAreaFakes::straight($request),
                        'other' => RestAreaFakes::turningAround($request),
                        default => null,
                    };
                }
            }

            return null;
        };
    }

    public function testOnlyRestAreasServingTheDirectionOfTravelAreShownAndTheRestAreLoggedWithWhy(): void
    {
        $places = (new FakePlaceSource())
            ->add('rest_area', self::north(120), CorridorServiceTest::lngAt(30), ['highway' => 'rest_area'], 'Eastbound side')
            ->add('rest_area', self::north(-120), CorridorServiceTest::lngAt(31), ['highway' => 'rest_area'], 'Westbound side')
            ->add('rest_area', self::north(300), CorridorServiceTest::lngAt(60), ['highway' => 'rest_area'], 'Nowhere to join');
        $service = RestAreaFakes::answering(self::byName([
            [self::north(120), 'serves'],
            [self::north(-120), 'other'],
            [self::north(300), 'none'],
        ]), $places);

        $analysis = $service->analyse(CorridorServiceTest::road(), []);

        self::assertSame(['Eastbound side'], array_column($analysis['rest_areas'], 'name'));
        self::assertSame('east', $analysis['rest_areas'][0]['direction']);
        self::assertSame(['serves' => 1, 'other_way' => 1, 'unknown' => 1], $analysis['counts']);

        $excluded = array_column($analysis['excluded'], null, 'name');
        self::assertSame(RestAreaCheck::OTHER_WAY, $excluded['Westbound side']['result']);
        self::assertStringContainsString('turning around', $excluded['Westbound side']['reason']);
        self::assertSame(RestAreaCheck::UNKNOWN, $excluded['Nowhere to join']['result']);
        self::assertStringContainsString('no access road', $excluded['Nowhere to join']['reason']);
    }

    public function testARestAreaReachableFromBothCarriagewaysServesBothDirections(): void
    {
        $median = (new FakePlaceSource())->add('rest_area', self::north(0), CorridorServiceTest::lngAt(30), ['highway' => 'rest_area'], 'Median rest area');
        $east = RestAreaFakes::servingAll($median)->analyse(CorridorServiceTest::road(), []);
        // The same road driven west: the points reversed.
        $west = RestAreaFakes::servingAll($median)->analyse(new RouteLine(array_reverse(CorridorServiceTest::road()->points)), []);

        self::assertSame('east', $east['rest_areas'][0]['direction']);
        self::assertSame('west', $west['rest_areas'][0]['direction']);
        self::assertSame('Median rest area', $west['rest_areas'][0]['name']);
    }

    public function testANameSayingTheOtherDirectionMakesItUnknownAndOneThatAgreesIsNoted(): void
    {
        $places = (new FakePlaceSource())
            ->add('rest_area', self::north(120), CorridorServiceTest::lngAt(20), ['highway' => 'rest_area'], 'Rest Area I-10 (West Bound)')
            ->add('rest_area', self::north(120), CorridorServiceTest::lngAt(70), ['highway' => 'rest_area'], 'Chambers County Eastbound Rest Area');

        $analysis = RestAreaFakes::servingAll($places)->analyse(CorridorServiceTest::road(), []);

        self::assertSame(['Chambers County Eastbound Rest Area'], array_column($analysis['rest_areas'], 'name'));
        self::assertStringContainsString('its name says eastbound too', $analysis['rest_areas'][0]['reason']);
        self::assertSame(RestAreaCheck::UNKNOWN, $analysis['excluded'][0]['result']);
        self::assertStringContainsString('its name says westbound but the road network says eastbound', $analysis['excluded'][0]['reason']);
    }

    public function testTheChecksStartOnTheRoutesOwnCarriagewayAndJoinTheRestAreaOnAMinorRoad(): void
    {
        $routing = new FakeRoutingProvider();
        $places = (new FakePlaceSource())->add('rest_area', self::north(120), CorridorServiceTest::lngAt(30), ['highway' => 'rest_area'], 'One');
        RestAreaFakes::answering(static fn (array $request): array => RestAreaFakes::straight($request), $places, $routing)->analyse(CorridorServiceTest::road(), []);

        $request = $routing->accessRequests[0];
        // 3 km either side of the rest area, heading east like the route.
        self::assertEqualsWithDelta(3000.0, RouteLine::distance([$request['from']['lat'], $request['from']['lng']], [CorridorServiceTest::latOff(0), CorridorServiceTest::lngAt(30)]), 30.0);
        self::assertEqualsWithDelta(90.0, $request['from']['heading'], 1.0);
        self::assertEqualsWithDelta(90.0, $request['to']['heading'], 1.0);
        self::assertSame(RestAreaDirections::RADIUS_M, $request['via']['radius_m']);

        $body = ValhallaProvider::accessBody($request);
        self::assertSame('through', $body['locations'][1]['type']);
        self::assertSame(['max_road_class' => 'service_other', 'exclude_ramp' => true], $body['locations'][1]['search_filter']);
        self::assertSame(90, $body['locations'][0]['heading']);
        self::assertSame('break', $body['locations'][2]['type']);
    }

    public function testCrossingBackOverTheHighwayAtAnExitIsNotTurningAround(): void
    {
        $line = CorridorServiceTest::road();
        $at = 30 * self::MILE;
        [$fromLat, $fromLng] = $line->pointAt($at - 3000);
        [$toLat, $toLng] = $line->pointAt($at + 3000);
        $back = static fn (float $metres): array => [$line->pointAt($at - $metres)[0] + 0.002, $line->pointAt($at - $metres)[1]];
        $path = static fn (float $metres): array => ['length_m' => 6000 + 2 * $metres + 400, 'points' => [[$fromLat, $fromLng], $line->pointAt($at), $back($metres), $line->pointAt($at), [$toLat, $toLng]]];

        // A welcome center across the road from its exit: back a few hundred metres.
        self::assertSame(RestAreaCheck::SERVES, RestAreaDirections::judge($path(500), $line, $at - 3000, $at + 3000)['result']);
        // The far carriageway: back a whole interchange.
        $far = RestAreaDirections::judge($path(1800), $line, $at - 3000, $at + 3000);
        self::assertSame(RestAreaCheck::OTHER_WAY, $far['result']);
        self::assertSame(1800.0, $far['backtrack_m']);
        self::assertSame(RestAreaCheck::UNKNOWN, RestAreaDirections::judge(null, $line, $at - 3000, $at + 3000)['result']);
    }

    public function testTheRoadsDirectionIsWhatSignsSay(): void
    {
        $east = CorridorServiceTest::road();
        $west = new RouteLine(array_reverse($east->points));
        // North-east, more east than north.
        $diagonal = new RouteLine([[40.0, -112.0], [40.5, -111.0]]);

        self::assertSame('east', RestAreaDirections::travelDirection($east, 50 * self::MILE, ['I 80']));
        self::assertSame('west', RestAreaDirections::travelDirection($west, 50 * self::MILE, ['I 80']));
        // An odd Interstate runs north and south, however it bends.
        self::assertSame('north', RestAreaDirections::travelDirection($diagonal, 20 * self::MILE, ['I 25']));
        self::assertSame('east', RestAreaDirections::travelDirection($diagonal, 20 * self::MILE, ['Main Street']));
        // The sign wins: "I 10 East" even where the road heads north-east.
        self::assertSame('east', RestAreaDirections::travelDirection($diagonal, 20 * self::MILE, ['I 10 East', 'US 180']));

        self::assertSame('west', RestAreaDirections::nameDirection(['name' => 'Rest Area I-10 (West Bound)']));
        self::assertSame('east', RestAreaDirections::nameDirection(['name' => 'Chambers County Eastbound Rest Area']));
        self::assertSame('south', RestAreaDirections::nameDirection(['name' => 'Rest Area', 'destination' => 'I-25 SB']));
        self::assertNull(RestAreaDirections::nameDirection(['name' => 'Eastbound and Westbound Rest Area']));
        self::assertNull(RestAreaDirections::nameDirection(['name' => 'Texas Travel Information Center at Anthony']));
    }

    public function testEachSaysHowFarTheNextOneIsAndLongStretchesWithNoneAreGaps(): void
    {
        $places = (new FakePlaceSource())
            ->add('rest_area', self::north(100), CorridorServiceTest::lngAt(10), ['highway' => 'rest_area', 'toilets' => 'yes'], null)
            ->add('rest_area', self::north(100), CorridorServiceTest::lngAt(40), ['highway' => 'rest_area'], null)
            ->add('rest_area', self::north(100), CorridorServiceTest::lngAt(160), ['tourism' => 'information', 'information' => 'office'], 'Texas Travel Information Center');
        $line = CorridorServiceTest::road(300);
        $analysis = RestAreaFakes::servingAll($places)->analyse($line, []);

        self::assertSame([30, 120, null], array_map(static fn (array $e): ?int => $e['next_m'] === null ? null : (int) round($e['next_m'] / self::MILE), $analysis['rest_areas']));
        self::assertSame([[40, 160, false], [160, 300, true]], array_map(static fn (array $g): array => [(int) round($g['from_m'] / self::MILE), (int) round($g['to_m'] / self::MILE), $g['to_destination']], $analysis['gaps']));
        self::assertSame(RestAreaService::KIND_WELCOME, $analysis['rest_areas'][2]['kind']);

        // As Look Ahead items: the strip's label, what is said after "in 10 miles", the gap.
        $look = new LookAheadService(new CorridorService($places), new FakeWeatherProvider(), new FakeTrafficProvider(), static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-15T18:00:00Z'), restAreas: RestAreaFakes::servingAll($places));
        $items = array_values(array_filter($look->build($line, 0.0, LookAheadServiceTest::context())['items'], static fn (array $i): bool => in_array($i['kind'], ['rest_area', 'rest_gap'], true)));

        // The gap is listed from where it starts: the rest area before it (a notice sorts first).
        self::assertSame(['rest_area', 'rest_gap', 'rest_area', 'rest_area'], array_column($items, 'kind'));
        self::assertSame('Rest area · next 30 mi', $items[0]['label']);
        self::assertSame('Eastbound rest area', $items[0]['spoken']);
        self::assertSame('The next one is 30 miles after that.', $items[0]['spoken_after']);
        self::assertStringContainsString('Restrooms', $items[0]['detail']);
        self::assertSame("It's the last one for 120 miles.", $items[2]['spoken_after']);
        self::assertSame('No rest area for 120 mi', $items[1]['title']);
        self::assertNull($items[1]['spoken']);
        // The first one past the 100-mile window is listed too: the next is always known.
        self::assertSame('Texas Travel Information Center', $items[3]['title']);
        self::assertSame('Eastbound welcome center', $items[3]['spoken']);
    }

    public function testAmenitiesAreOnlyWhatTheDataSays(): void
    {
        self::assertSame([], RestAreaService::amenities(['highway' => 'rest_area']));
        self::assertSame(
            ['Restrooms', 'RV and truck parking', 'Pet area', 'Drinking water', 'Open 24 hours', 'No overnight parking', 'Stay limit: 2 hours'],
            RestAreaService::amenities(['toilets' => 'yes', 'hgv' => 'designated', 'capacity:caravans' => '6', 'dog' => 'leashed', 'drinking_water' => 'yes', 'opening_hours' => '24/7', 'overnight' => 'no', 'maxstay' => '2 h']),
        );
        self::assertSame(['Truck parking'], RestAreaService::amenities(['capacity:hgv' => '20', 'toilets' => 'no']));
    }

    public function testOneRestAreaMappedAsSeveralObjectsIsOneEntryAndAChainsServicesAreNotRestAreas(): void
    {
        $places = (new FakePlaceSource())
            ->add('rest_area', self::north(120), CorridorServiceTest::lngAt(30), ['highway' => 'rest_area', 'toilets' => 'yes'], null)
            ->add('rest_area', self::north(150), CorridorServiceTest::lngAt(30.1), ['tourism' => 'information', 'information' => 'office', 'dog' => 'yes'], 'Louisiana Welcome Center')
            ->add('rest_area', self::north(200), CorridorServiceTest::lngAt(70), ['highway' => 'services', 'brand' => 'Love\'s'], 'Love\'s Travel Stop');

        $analysis = RestAreaFakes::servingAll($places)->analyse(CorridorServiceTest::road(), []);

        self::assertCount(1, $analysis['rest_areas']);
        self::assertSame('Louisiana Welcome Center', $analysis['rest_areas'][0]['name']);
        self::assertSame(['Pet area', 'Restrooms'], array_values(array_intersect(['Pet area', 'Restrooms'], $analysis['rest_areas'][0]['amenities'])));
        self::assertSame(2, array_sum($analysis['counts']));
    }

    public function testWithTheRoutingEngineDownNothingIsShownAndTheAnalysisIsIncomplete(): void
    {
        $routing = new FakeRoutingProvider();
        $routing->accessFailure = RoutingException::unavailable();
        $places = (new FakePlaceSource())->add('rest_area', self::north(120), CorridorServiceTest::lngAt(30), ['highway' => 'rest_area'], 'One');
        $analysis = (new RestAreaService(new CorridorService($places), new RestAreaDirections($routing, false), ''))->analyse(CorridorServiceTest::road(), []);

        self::assertSame([], $analysis['rest_areas']);
        self::assertTrue($analysis['incomplete']);
        self::assertSame('routing engine unavailable', $analysis['excluded'][0]['reason']);
    }

    public function testWithoutARestAreaServiceLookAheadShowsNoRestAreas(): void
    {
        $places = (new FakePlaceSource())->add('rest_area', self::north(120), CorridorServiceTest::lngAt(30), ['highway' => 'rest_area'], 'One');
        $look = new LookAheadService(new CorridorService($places), new FakeWeatherProvider(), new FakeTrafficProvider(), static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-15T18:00:00Z'));

        self::assertSame([], array_filter($look->build(CorridorServiceTest::road(), 0.0, LookAheadServiceTest::context())['items'], static fn (array $i): bool => in_array($i['kind'], ['rest_area', 'rest_gap'], true)));
    }
}
