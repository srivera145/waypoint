<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Services\Maps\DevRegions;
use Keel\App\Services\Maps\MapTiles;
use PHPUnit\Framework\TestCase;

/** DEV_REGIONS: which states, the connector they need, and the files they map to. */
class DevRegionsTest extends TestCase
{
    private array $backup = [];

    protected function setUp(): void
    {
        foreach (['DEV_REGIONS', 'MAP_TILES_PATH', 'MAP_TILES_URL'] as $key) {
            $this->backup[$key] = $_ENV[$key] ?? null;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->backup as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
    }

    private function set(string $key, string $value): void
    {
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    public function testTheListIsReadInOrderAndNamesTheSet(): void
    {
        $this->set('DEV_REGIONS', ' Utah, new-mexico ,utah,');

        self::assertSame(['utah', 'new-mexico'], DevRegions::names());
        self::assertSame('utah+new-mexico', DevRegions::setName());

        $this->set('DEV_REGIONS', '');
        self::assertSame([], DevRegions::names());
        self::assertNull(DevRegions::setName());
        self::assertNull(DevRegions::tilesPath());
    }

    public function testUtahAndNewMexicoBringTheFourCornersConnectorAndUtahAloneDoesNot(): void
    {
        $catalog = DevRegions::catalog();

        $both = DevRegions::resolve(['utah', 'new-mexico'], $catalog);
        self::assertSame(['utah', 'new-mexico'], array_keys($both['regions']));
        self::assertSame(['four-corners'], array_keys($both['connectors']));

        $utah = DevRegions::resolve(['utah'], $catalog);
        self::assertSame([], $utah['connectors']);
    }

    public function testCoverageNamesTheStatesForPeople(): void
    {
        $catalog = ['regions' => ['utah' => ['name' => 'Utah'], 'new-mexico' => ['name' => 'New Mexico'], 'florida' => ['name' => 'Florida']]];

        self::assertSame('Utah', DevRegions::coverage(['utah'], $catalog));
        self::assertSame('Utah and New Mexico', DevRegions::coverage(['utah', 'new-mexico'], $catalog));
        self::assertSame('Utah, New Mexico and Florida', DevRegions::coverage(['utah', 'new-mexico', 'florida'], $catalog));
        self::assertNull(DevRegions::coverage(['atlantis'], $catalog), 'A name the catalog lacks says nothing rather than failing the search.');

        $this->set('DEV_REGIONS', '');
        self::assertNull(DevRegions::coverage(), 'Whole-country data: no coverage line.');

        $this->set('DEV_REGIONS', 'utah,new-mexico');
        self::assertSame('Utah and New Mexico', DevRegions::coverage());

        $this->set('DEV_REGIONS', 'us');
        self::assertSame('the United States', DevRegions::coverage());
    }

    public function testTheWholeCountryIsOneExtractWithNoSearchBoxAndGeofabriksBoundary(): void
    {
        $this->set('DEV_REGIONS', 'us');
        $resolved = DevRegions::resolve(['us'], DevRegions::catalog());

        self::assertSame([], $resolved['connectors']);
        self::assertArrayNotHasKey('bbox', $resolved['regions']['us'], 'Place search takes the whole USA dump.');
        self::assertSame('https://download.geofabrik.de/north-america/us-latest.osm.pbf', $resolved['regions']['us']['pbf_url']);
        self::assertStringEndsWith('/us.poly', $resolved['regions']['us']['poly_url']);
        self::assertSame(['us'], array_keys(DevRegions::placesPbfs()));
        self::assertSame('us', DevRegions::setName());
    }

    public function testAStateTheCatalogLacksIsRefusedWithAWayOn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Add it there first');

        DevRegions::resolve(['utah', 'atlantis'], DevRegions::catalog());
    }

    public function testEveryRegionInTheCatalogIsComplete(): void
    {
        foreach (DevRegions::catalog()['regions'] as $name => $region) {
            self::assertMatchesRegularExpression('#^https://download\.geofabrik\.de/.+-latest\.osm\.pbf$#', $region['pbf_url'], $name);
            self::assertNotSame('', trim((string) ($region['name'] ?? '')), "{$name} has a name for people");

            if (!isset($region['bbox'])) {
                // The whole country: tiles cut to Geofabrik's own boundary for the extract.
                self::assertMatchesRegularExpression('#^https://download\.geofabrik\.de/.+\.poly$#', $region['poly_url'] ?? '', $name);
                continue;
            }

            [$west, $south, $east, $north] = $region['bbox'];
            self::assertLessThan($east, $west, $name);
            self::assertLessThan($north, $south, $name);
            self::assertSame($region['outline'][0], end($region['outline']), "{$name}'s outline is a closed ring");

            foreach ($region['outline'] as [$lon, $lat]) {
                // The outline (map tiles) contains the box (search), give or take its margin.
                self::assertGreaterThanOrEqual($west - 0.05, $lon, $name);
                self::assertLessThanOrEqual($east + 0.05, $lon, $name);
                self::assertGreaterThanOrEqual($south - 0.05, $lat, $name);
                self::assertLessThanOrEqual($north + 0.05, $lat, $name);
            }
        }
    }

    public function testThePlacesImportReadsEachStateAndEachConnectorStrip(): void
    {
        $this->set('DEV_REGIONS', 'utah,new-mexico');

        $pbfs = DevRegions::placesPbfs();

        self::assertSame(['utah', 'new-mexico', 'four-corners (colorado)', 'four-corners (arizona)'], array_keys($pbfs));
        self::assertStringEndsWith('/docker/valhalla/custom_files/downloads/utah-latest.osm.pbf', str_replace('\\', '/', $pbfs['utah']));
        self::assertStringEndsWith('/downloads/four-corners-arizona.osm.pbf', str_replace('\\', '/', $pbfs['four-corners (arizona)']));
    }

    public function testTheBasemapIsTheRegionsArchiveOnceItExistsElseMapTilesPath(): void
    {
        $handPicked = tempnam(sys_get_temp_dir(), 'tiles');
        $this->set('MAP_TILES_URL', '');
        $this->set('MAP_TILES_PATH', $handPicked);

        // A set with no archive built yet: MAP_TILES_PATH still serves.
        $this->set('DEV_REGIONS', 'utah,test-region-' . bin2hex(random_bytes(3)));
        self::assertSame($handPicked, MapTiles::localPath());

        // Built: the set's archive wins.
        $this->set('DEV_REGIONS', 'unit-test-' . bin2hex(random_bytes(3)));
        $archive = DevRegions::tilesPath();
        file_put_contents($archive, 'PMTiles');

        try {
            self::assertSame($archive, MapTiles::localPath());
        } finally {
            unlink($archive);
            unlink($handPicked);
        }
    }
}
