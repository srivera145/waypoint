<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\LookAheadService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Overnight\OvernightSearch;
use Keel\App\Services\Overnight\OvernightStopValidator;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeOvernightSource;
use Tests\Support\FakePlaceSource;
use Tests\Support\FakeTrafficProvider;
use Tests\Support\FakeWeatherProvider;

/**
 * "Find a place to stop for the night" along a route, and overnight stops in Look Ahead. The
 * test road runs due east at 60 mph, so a mile is a minute.
 */
class OvernightSearchTest extends TestCase
{
    private const MILE = RouteLine::METRES_PER_MILE;

    private static function search(FakeOvernightSource $stops, ?FakePlaceSource $places = null, float $fromMiles = 0.0, int $hours = 2, bool $large = true, float $roadMiles = 300): array
    {
        $service = new OvernightSearch(new CorridorService($places ?? new FakePlaceSource()), $stops);

        return $service->search(CorridorServiceTest::road($roadMiles), $fromMiles * self::MILE, $hours, $large);
    }

    private static function names(array $result): array
    {
        return array_column($result['results'], 'name');
    }

    public function testPlacesAheadWithinTheRangeAndAFewMilesOffTheRouteSoonestFirst(): void
    {
        $stops = (new FakeOvernightSource())
            ->add(CorridorServiceTest::latOff(0.2), CorridorServiceTest::lngAt(90), ['name' => 'In 90 miles'])
            ->add(CorridorServiceTest::latOff(0.1), CorridorServiceTest::lngAt(40), ['name' => 'In 40 miles'])
            ->add(CorridorServiceTest::latOff(2.5), CorridorServiceTest::lngAt(60), ['name' => 'Two and a half miles off'])
            ->add(CorridorServiceTest::latOff(4.0), CorridorServiceTest::lngAt(70), ['name' => 'Four miles off'])
            ->add(CorridorServiceTest::latOff(0.1), CorridorServiceTest::lngAt(140), ['name' => 'Over two hours ahead'])
            ->add(CorridorServiceTest::latOff(0.1), CorridorServiceTest::lngAt(5), ['name' => 'Behind']);

        $result = self::search($stops, fromMiles: 10);

        self::assertSame(['In 40 miles', 'Two and a half miles off', 'In 90 miles'], self::names($result));
        self::assertSame(2, $result['range_h']);
        self::assertEqualsWithDelta(130 * self::MILE, $result['to_m'], 50.0, 'Two hours at 60 mph from mile 10.');

        $first = $result['results'][0];
        self::assertEqualsWithDelta(30 * self::MILE, $first['distance_m'], 0.2 * self::MILE);
        self::assertEqualsWithDelta(30 * 60, $first['time_s'], 60);
        self::assertSame('stop:2', $first['ref']);

        self::assertContains('Over two hours ahead', self::names(self::search($stops, fromMiles: 10, hours: 3)));
    }

    public function testADetourCountsTowardTheTimeSoAPlaceOnTheRouteCanComeFirst(): void
    {
        // Two miles off at mile 50 is about 50 + 5.6 minutes away; on the route at mile 53, 53.
        $stops = (new FakeOvernightSource())->add(CorridorServiceTest::latOff(2.0), CorridorServiceTest::lngAt(50), ['name' => 'Off the road']);
        $places = (new FakePlaceSource())->add('campground', CorridorServiceTest::latOff(0.05), CorridorServiceTest::lngAt(53), ['tourism' => 'caravan_site'], 'Beside the road');

        $result = self::search($stops, $places);

        self::assertSame(['Beside the road', 'Off the road'], self::names($result));
        self::assertGreaterThan($result['results'][0]['time_s'], $result['results'][1]['time_s']);
        self::assertLessThan($result['results'][0]['distance_m'], $result['results'][1]['distance_m'] - 0.5 * self::MILE, 'Nearer along the road, later by time.');
    }

    public function testCampgroundsAreUnknownAndNeverTwiceOrWhereRvsAreTurnedAway(): void
    {
        $stops = (new FakeOvernightSource())->add(CorridorServiceTest::latOff(0.3), CorridorServiceTest::lngAt(20), [
            'name' => 'Pine Lake RV Park', 'osm_ref' => 'node:1001', 'rv_hookups' => 'yes', 'hookup_types' => ['50A', 'water'],
            'reservable' => 'yes', 'reservation_url' => 'https://example.test/book', 'status_source' => 'admin', 'last_verified_at' => '2026-12-01 00:00:00',
        ]);
        $places = (new FakePlaceSource())
            ->add('campground', CorridorServiceTest::latOff(0.3), CorridorServiceTest::lngAt(20), ['tourism' => 'caravan_site'], 'Pine Lake RV Park')
            ->add('campground', CorridorServiceTest::latOff(0.5), CorridorServiceTest::lngAt(30), ['tourism' => 'camp_site'], 'Cedar Campground')
            ->add('campground', CorridorServiceTest::latOff(0.5), CorridorServiceTest::lngAt(35), ['tourism' => 'camp_site', 'caravans' => 'no'], 'Tents Only Meadow')
            ->add('campground', CorridorServiceTest::latOff(0.5), CorridorServiceTest::lngAt(36), ['tourism' => 'camp_site', 'tents' => 'only'], 'Walk-in Sites');

        $result = self::search($stops, $places);

        self::assertSame(['Pine Lake RV Park', 'Cedar Campground'], self::names($result));
        [$stop, $campground] = $result['results'];

        self::assertSame('stop', $stop['kind']);
        self::assertSame('yes', $stop['rv_hookups']);
        self::assertSame(['50A', 'water'], $stop['hookup_types']);
        self::assertSame('admin', $stop['confirmed_by']);
        self::assertSame('2026-12-01', $stop['last_verified']);
        self::assertSame('https://example.test/book', $stop['reservation_url']);

        self::assertSame('campground', $campground['kind']);
        self::assertSame('osm:node:1002', $campground['ref']);
        self::assertSame('unknown', $campground['rv_hookups']);
        self::assertSame('unknown', $campground['reservable']);
        self::assertNull($campground['confirmed_by']);

        // A car can use a tents-only site.
        self::assertContains('Walk-in Sites', self::names(self::search($stops, $places, large: false)));
    }

    public function testConfirmedHookupsAndTheWholeRangeMakeTheListNotJustTheNearestCampgrounds(): void
    {
        // A dozen unnamed campgrounds in the first 15 miles, a named one and a confirmed stop later.
        $places = new FakePlaceSource();
        for ($i = 0; $i < 12; $i++) {
            $places->add('campground', CorridorServiceTest::latOff(0.2), CorridorServiceTest::lngAt(3 + $i), ['tourism' => 'camp_site']);
        }
        $places->add('campground', CorridorServiceTest::latOff(0.2), CorridorServiceTest::lngAt(70), ['tourism' => 'caravan_site'], 'Bayou RV Park');
        $stops = (new FakeOvernightSource())->add(CorridorServiceTest::latOff(0.1), CorridorServiceTest::lngAt(100), ['name' => 'Confirmed Stop', 'rv_hookups' => 'yes']);

        $results = self::search($stops, $places)['results'];
        $names = array_column($results, 'name');

        self::assertCount(OvernightSearch::MAX_RESULTS, $results);
        self::assertContains('Confirmed Stop', $names);
        self::assertContains('Bayou RV Park', $names);
        self::assertSame(OvernightSearch::RANK_CONFIRMED, $results[array_search('Confirmed Stop', $names, true)]['rank']);
        self::assertSame(OvernightSearch::RANK_UNNAMED, $results[0]['rank']);
        self::assertSame('Unnamed campground', $results[0]['name']);
        $times = array_column($results, 'time_s');
        $sorted = $times;
        sort($sorted);
        self::assertSame($sorted, $times, 'Soonest first.');
    }

    public function testHookupTypesNeverGoWithUnconfirmedHookups(): void
    {
        // As if the row had types without a yes (the validator never lets that in).
        $stops = (new FakeOvernightSource())->add(CorridorServiceTest::latOff(0.1), CorridorServiceTest::lngAt(20), ['rv_hookups' => 'unknown', 'hookup_types' => ['50A']]);

        [$result] = self::search($stops)['results'];

        self::assertSame('unknown', $result['rv_hookups']);
        self::assertSame([], $result['hookup_types']);
        self::assertNull($result['confirmed_by']);
    }

    public function testAChainIsKnownByItsShortName(): void
    {
        self::assertSame('Love\'s', OvernightSearch::shortName(['brand' => 'Love\'s', 'name' => 'Love\'s Travel Stop #512']));
        self::assertSame('Cedar Campground', OvernightSearch::shortName(['brand' => null, 'name' => 'Cedar Campground']));
        self::assertSame('KOA', OvernightSearch::shortName(['brand' => 'KOA', 'name' => 'Lake Charles Kampgrounds of America Journey']));
    }

    public function testLookAheadListsOnlyConfirmedHookupsAndMergesTheSamePlace(): void
    {
        $places = (new FakePlaceSource())
            ->add('junction', CorridorServiceTest::latOff(0.003), CorridorServiceTest::lngAt(19.7), ['highway' => 'motorway_junction', 'ref' => '155'])
            ->add('fuel', CorridorServiceTest::latOff(0.15), CorridorServiceTest::lngAt(20), ['brand' => 'Love\'s'], 'Love\'s Travel Stop');
        $stops = (new FakeOvernightSource())
            ->add(CorridorServiceTest::latOff(0.15), CorridorServiceTest::lngAt(20), ['name' => 'Love\'s Travel Stop', 'brand' => 'Love\'s', 'osm_ref' => 'node:1002', 'rv_hookups' => 'yes', 'hookup_types' => ['30A', '50A']])
            ->add(CorridorServiceTest::latOff(0.2), CorridorServiceTest::lngAt(40), ['name' => 'Unconfirmed Lot', 'rv_hookups' => 'unknown'])
            ->add(CorridorServiceTest::latOff(0.2), CorridorServiceTest::lngAt(50), ['name' => 'No Hookups Lot', 'rv_hookups' => 'no']);
        $service = new LookAheadService(new CorridorService($places), new FakeWeatherProvider([]), new FakeTrafficProvider([]), static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-15T18:00:00Z'), $stops);

        $items = $service->build(CorridorServiceTest::road(150), 0.0, LookAheadServiceTest::context(['vehicle_type' => 'rv']))['items'];
        $kinds = array_column($items, 'kind');

        self::assertSame(1, count(array_keys($kinds, 'overnight', true)));
        self::assertNotContains('truck_stop', $kinds, 'The Love\'s is one line: the overnight stop.');
        $stop = $items[array_search('overnight', $kinds, true)];
        self::assertSame('Love\'s · RV hookups · Exit 155', $stop['label']);
        self::assertSame('155', $stop['exit']);
        self::assertSame('Love\'s with RV hookups', $stop['spoken']);
        self::assertStringContainsString('RV hookups confirmed · 30A, 50A', $stop['detail']);
        self::assertSame('stop:1', $stop['ref']);
        self::assertNotContains('Unconfirmed Lot', array_column($items, 'title'));
        self::assertNotContains('No Hookups Lot', array_column($items, 'title'));

        // Without an overnight source (unit tests elsewhere, say), nothing changes.
        $plain = (new LookAheadService(new CorridorService($places), new FakeWeatherProvider([]), new FakeTrafficProvider([])))->build(CorridorServiceTest::road(150), 0.0, LookAheadServiceTest::context(['vehicle_type' => 'rv']))['items'];
        self::assertContains('truck_stop', array_column($plain, 'kind'));
        self::assertNotContains('overnight', array_column($plain, 'kind'));
    }

    public function testTheRouteLineFindsWhereTheVehicleIsAfterSoManySeconds(): void
    {
        $road = CorridorServiceTest::road(100);

        self::assertSame(0.0, $road->alongAtTime(-5));
        self::assertEqualsWithDelta(30 * self::MILE, $road->alongAtTime(30 * 60), 1.0);
        self::assertEqualsWithDelta(30 * 60, $road->timeAt($road->alongAtTime(30 * 60)), 0.01);
        self::assertSame($road->total, $road->alongAtTime(1e9));
    }

    public function testTheValidatorAcceptsAGoodStopAndSaysWhatToFixInABadOne(): void
    {
        [$values, $errors] = OvernightStopValidator::validate([
            'name' => '  Love\'s Travel Stop  ', 'brand' => 'Love\'s', 'lat' => '30.0838', 'lng' => '-94.1265',
            'rv_hookups' => 'Yes', 'hookup_types' => '30A; 50amp ;water', 'sites' => '6', 'reservable' => 'yes',
            'reservation_url' => 'https://example.test/book', 'source' => 'Called the store, 2026-12-10', 'last_verified' => '2026-12-10',
        ]);

        self::assertSame([], $errors);
        self::assertSame('Love\'s Travel Stop', $values['name']);
        self::assertSame('yes', $values['rv_hookups']);
        self::assertSame(['30A', '50A', 'water'], $values['hookup_types']);
        self::assertSame(6, $values['sites']);
        self::assertSame('2026-12-10 00:00:00', $values['last_verified_at']);

        [, $errors] = OvernightStopValidator::validate([
            'name' => '', 'lat' => '95', 'lng' => 'west', 'rv_hookups' => 'maybe', 'hookup_types' => '50A',
            'sites' => '-2', 'reservable' => 'perhaps', 'reservation_url' => 'javascript:alert(1)', 'source' => '', 'last_verified' => '2099-01-01',
        ]);

        self::assertSame(['name', 'lat', 'lng', 'rv_hookups', 'reservable', 'hookup_types', 'sites', 'reservation_url', 'source', 'last_verified'], array_keys($errors));
        self::assertSame('Hookup types can only be given when RV hookups is yes.', $errors['hookup_types']);

        [, $errors] = OvernightStopValidator::validate(['name' => 'X', 'lat' => '30', 'lng' => '-94', 'source' => 'Visit', 'hookup_types' => 'electric']);
        self::assertStringContainsString('"electric" isn\'t one', $errors['hookup_types']);
    }
}
