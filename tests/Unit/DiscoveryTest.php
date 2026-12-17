<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\Discovery\DiscoveryPlanner;
use Keel\App\Services\Discovery\FactBrief;
use Keel\App\Services\Discovery\FactService;
use Keel\App\Services\Discovery\FactValidator;
use Keel\App\Services\Geocoding\PlaceResult;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\Trivia\ClaudeTriviaProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeGeocodingProvider;
use Tests\Support\FakePlaceSource;

/**
 * Discovery on the server: where a route crosses into a state, enters a town or passes a
 * landmark (DiscoveryPlanner), and what of the fact writer's answer may be stored (FactValidator).
 * The road is CorridorServiceTest's, heading east; the geocoder says where each point is by how
 * far east it is: New Mexico up to mile 40 and Texas after; Las Cruces (the start) to mile 5,
 * Anthony for under a mile at 30, El Paso from mile 45 to 80.
 */
class DiscoveryTest extends TestCase
{
    private const MILE = RouteLine::METRES_PER_MILE;

    private static function geocoder(): FakeGeocodingProvider
    {
        $mileOf = static fn (float $lng): float => ($lng - CorridorServiceTest::lngAt(0)) / (CorridorServiceTest::lngAt(1) - CorridorServiceTest::lngAt(0));

        return new FakeGeocodingProvider([], null, static function (float $lat, float $lng) use ($mileOf): PlaceResult {
            $mile = $mileOf($lng);
            $state = $mile < 40.0 ? 'New Mexico' : 'Texas';
            $city = match (true) {
                $mile < 5.0 => 'Las Cruces',
                $mile >= 30.0 && $mile < 30.7 => 'Anthony',
                $mile >= 45.0 && $mile < 80.0 => 'El Paso',
                default => null,
            };

            return new PlaceResult('a road', null, $lat, $lng, county: $state === 'Texas' ? 'El Paso County' : 'Doña Ana County', state: $state, city: $city);
        });
    }

    public function testStateLinesTownsAndLandmarksAreFoundAlongTheRoute(): void
    {
        $places = (new FakePlaceSource())
            ->add('landmark', CorridorServiceTest::latOff(1.0), CorridorServiceTest::lngAt(60), ['tourism' => 'museum'], 'El Paso Museum of Art')
            // Too many of these to be worth a fact.
            ->add('landmark', CorridorServiceTest::latOff(0.5), CorridorServiceTest::lngAt(20), ['natural' => 'water', 'water' => 'lake'], 'Some Lake')
            // Too far from the road.
            ->add('landmark', CorridorServiceTest::latOff(6.0), CorridorServiceTest::lngAt(90), ['historic' => 'fort'], 'Far Fort');
        $plan = (new DiscoveryPlanner(self::geocoder(), $places))->plan(CorridorServiceTest::road(100));
        $triggers = array_column($plan['triggers'], null, 'place_ref');

        self::assertSame(['state:texas', 'town:texas:el-paso', 'osm:node1001'], array_keys($triggers));

        $texas = $triggers['state:texas'];
        self::assertSame('Texas', $texas['name']);
        // Narrowed down from 1 km samples to about 60 m.
        self::assertEqualsWithDelta(40 * self::MILE, $texas['along_m'], 80.0);
        self::assertSame('texas', $texas['region_key']);
        self::assertEqualsWithDelta(70 * self::MILE, $texas['until_m'], 100.0);

        $elPaso = $triggers['town:texas:el-paso'];
        self::assertEqualsWithDelta(45 * self::MILE, $elPaso['along_m'], 300.0);
        self::assertEqualsWithDelta(80 * self::MILE, $elPaso['until_m'], 1000.0);
        self::assertSame('texas:el-paso-county', $elPaso['region_key']);

        // The landmark is said from half a mile before the road passes it.
        self::assertSame('museum', $triggers['osm:node1001']['landmark_kind']);
        self::assertEqualsWithDelta(59.5 * self::MILE, $triggers['osm:node1001']['along_m'], 100.0);

        // Las Cruces is where the drive starts (not "entered"); Anthony was under two samples.
        self::assertSame(1, $plan['stats']['towns'], json_encode($plan['stats']));
    }

    public function testTownsEnteredCloseTogetherKeepTheOneTheRouteIsInLongestButAStateLineAlwaysStays(): void
    {
        $line = CorridorServiceTest::road(100);
        $at = static fn (string $kind, string $name, float $from, float $to, ?string $landmark = null): array => [
            'key' => "{$kind}:{$name}", 'kind' => $kind, 'name' => $name, 'place_ref' => "{$kind}:{$name}", 'landmark_kind' => $landmark,
            'along_m' => $from * self::MILE, 'until_m' => $to * self::MILE, 'time_s' => (int) round($line->timeAt($from * self::MILE)),
        ];

        $kept = DiscoveryPlanner::thin($line, [
            $at('town', 'Vado', 20, 22),
            $at('town', 'Anthony', 22.5, 26),
            $at('state', 'Texas', 26, 50),
            $at('town', 'El Paso', 29, 46),
            $at('landmark', 'Cristo Rey', 30, 31, 'peak'),
            $at('landmark', 'A museum', 60, 61, 'museum'),
        ]);

        self::assertSame(['Anthony', 'Texas', 'El Paso', 'A museum'], array_column($kept, 'name'));
    }

    public function testOnlyFactsFitToBeSpokenAreKept(): void
    {
        $brief = new FactBrief([
            ['ref' => 'town:texas:el-paso', 'kind' => 'town', 'name' => 'El Paso', 'region_key' => 'texas:el-paso-county'],
            ['ref' => 'state:texas', 'kind' => 'state', 'name' => 'Texas', 'region_key' => 'texas'],
        ]);
        $fact = static fn (array $overrides): array => $overrides + ['place_ref' => 'town:texas:el-paso', 'fact' => 'El Paso sits beside the Rio Grande', 'category' => 'geography', 'confidence' => 0.9, 'time_sensitive' => false, 'expires_at' => null];
        $raw = json_encode(['facts' => [
            $fact([]),
            $fact(['fact' => 'The Franklin Mountains rise right in the middle of El Paso, which makes it one of the few big American cities split in two by a mountain range that you can see from almost every single street in town, on a clear day or a cloudy one.']),
            $fact(['place_ref' => 'town:texas:somewhere-else']),
            $fact(['fact' => 'El Paso has a star on a mountain.', 'confidence' => 0.6]),
            $fact(['fact' => 'Did you know El Paso means the pass?']),
            $fact(['fact' => 'El Paso (the pass) is old.']),
            $fact(['fact' => 'El Paso has the best tacos.']),
            $fact(['fact' => 'El Paso hosts the Sun Bowl, the second oldest bowl game.', 'category' => 'sports', 'time_sensitive' => true, 'expires_at' => null]),
            $fact(['fact' => 'El Paso sits right beside the Rio Grande river.']),
            $fact(['place_ref' => 'state:texas', 'fact' => 'Texas was an independent republic for almost ten years.', 'category' => 'history']),
        ]]);

        $result = FactValidator::batch((string) $raw, $brief, [['place_ref' => 'state:texas', 'fact' => 'Texas was its own republic for nearly ten years before joining the union.']]);

        self::assertSame(['El Paso sits beside the Rio Grande.'], array_column($result['facts'], 'fact'));
        self::assertSame('texas:el-paso-county', $result['facts'][0]['region_key']);
        self::assertSame('El Paso', $result['facts'][0]['place_name']);
        self::assertSame([
            '#1: too long',
            '#2: not a place that was asked for',
            '#3: low confidence',
            '#4: a question',
            '#5: brackets or a link',
            '#6: an opinion',
            '#7: time-sensitive with no future expiry',
            '#8: repeats a known fact',
            '#9: repeats a known fact',
        ], $result['dropped']);
        self::assertSame(['malformed: not a JSON list of facts'], FactValidator::batch('not json', $brief)['dropped']);
    }

    public function testFactsAreMadeReadyForStateLinesAndWhatCouldBeSaidInTheNextNinetyMinutes(): void
    {
        $line = CorridorServiceTest::road(200);
        $trigger = static fn (string $kind, string $name, float $mile): array => ['kind' => $kind, 'name' => $name, 'place_ref' => "{$kind}:{$name}", 'along_m' => $mile * self::MILE, 'until_m' => ($mile + 3) * self::MILE, 'time_s' => (int) round($line->timeAt($mile * self::MILE))];
        $plan = ['triggers' => [
            $trigger('town', 'Behind', 2),
            $trigger('town', 'A', 12),
            $trigger('town', 'B', 16),
            $trigger('state', 'Texas', 18),
            $trigger('town', 'C', 40),
            $trigger('town', 'Far', 150),
        ]];

        // Occasional: facts 20 minutes apart at most, so towns 15 minutes apart are enough.
        $names = array_column(FactService::targets($plan, $line, 10 * self::MILE, 1200), 'name');

        self::assertSame(['A', 'Texas', 'C'], $names);
    }

    public function testTheWriterIsGivenThePlacesAndWhatIsAlreadyKnown(): void
    {
        $brief = (new FactBrief([['ref' => 'town:texas:el-paso', 'kind' => 'town', 'name' => 'El Paso', 'county' => 'El Paso County', 'state' => 'Texas', 'region_key' => 'texas:el-paso-county']], 3))
            ->withAvoid([['place_ref' => 'town:texas:el-paso', 'fact' => 'El Paso sits beside the Rio Grande.']]);
        $prompt = ClaudeTriviaProvider::factPrompt($brief, '2026-12-15');

        self::assertStringContainsString('Write 3 facts for every one of these places (1 of them, 3 facts in all)', $prompt);
        self::assertStringContainsString('"place_ref": "town:texas:el-paso"', $prompt);
        self::assertStringContainsString('- town:texas:el-paso: El Paso sits beside the Rio Grande.', $prompt);
        self::assertStringNotContainsString('region_key', $prompt);

        $item = ClaudeTriviaProvider::factSchema()['properties']['facts']['items'];
        self::assertSame(['place_ref', 'fact', 'category', 'confidence', 'time_sensitive', 'expires_at'], $item['required']);
    }
}
