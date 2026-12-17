<?php

declare(strict_types=1);

namespace Tests\Unit;

use Keel\App\Models\Place;
use Keel\App\Services\Places\PlaceImporter;
use Keel\Core\Database;
use Tests\TestCase;

/** The category rules, and that importing the same lines twice adds nothing. */
class PlaceImporterTest extends TestCase
{
    public function testCategories(): void
    {
        self::assertSame('fuel', PlaceImporter::category(['amenity' => 'fuel']));
        self::assertSame('truck_stop', PlaceImporter::category(['amenity' => 'fuel', 'hgv' => 'yes']));
        self::assertSame('truck_stop', PlaceImporter::category(['amenity' => 'fuel', 'fuel:HGV_diesel' => 'yes']));
        self::assertSame('truck_stop', PlaceImporter::category(['highway' => 'services', 'hgv' => 'designated']));
        self::assertSame('rest_area', PlaceImporter::category(['highway' => 'services']));
        self::assertSame('rest_area', PlaceImporter::category(['highway' => 'rest_area']));
        self::assertSame('food', PlaceImporter::category(['amenity' => 'fast_food']));
        self::assertSame('food', PlaceImporter::category(['amenity' => 'cafe']));
        self::assertSame('campground', PlaceImporter::category(['tourism' => 'caravan_site']));
        self::assertSame('dump_station', PlaceImporter::category(['amenity' => 'sanitary_dump_station']));
        self::assertNull(PlaceImporter::category(['amenity' => 'fuel', 'access' => 'private']));
        self::assertNull(PlaceImporter::category(['amenity' => 'bank']));
    }

    public function testExitsAndConstruction(): void
    {
        self::assertSame('junction', PlaceImporter::category(['highway' => 'motorway_junction', 'ref' => '155']));
        self::assertNull(PlaceImporter::category(['highway' => 'motorway_junction']), 'an exit with no number says nothing');
        self::assertSame('155', PlaceImporter::exitNumber(['ref' => '155']));
        self::assertSame('12A', PlaceImporter::exitNumber(['ref' => '12A;12B']));
        self::assertSame('7', PlaceImporter::exitNumber(['junction:ref' => '7']));

        self::assertSame('construction', PlaceImporter::category(['highway' => 'construction', 'construction' => 'motorway']));
        self::assertSame('construction', PlaceImporter::category(['highway' => 'construction']));
        self::assertSame('construction', PlaceImporter::category(['highway' => 'construction', 'construction' => 'primary', 'access' => 'no']), 'closed while it is built');
        self::assertSame('construction', PlaceImporter::category(['highway' => 'trunk', 'construction' => 'minor']));
        self::assertNull(PlaceImporter::category(['highway' => 'construction', 'construction' => 'footway']));
        self::assertNull(PlaceImporter::category(['highway' => 'construction', 'construction' => 'residential']));
        self::assertNull(PlaceImporter::category(['highway' => 'primary', 'construction' => 'no']));
        self::assertNull(PlaceImporter::category(['highway' => 'service', 'construction' => 'yes']));
    }

    public function testAConstructionLineIsKeptSimplifiedAndOnlyChosenCategoriesAreWritten(): void
    {
        $line = [];
        for ($i = 0; $i < 60; $i++) {
            $line[] = [30.0 + $i * 0.001, -94.0];
        }

        $simple = PlaceImporter::simplifyLine($line);
        self::assertCount(PlaceImporter::LINE_POINTS, $simple);
        self::assertSame([30.0, -94.0], $simple[0]);
        self::assertSame([30.059, -94.0], end($simple));
        self::assertNull(PlaceImporter::simplifyLine([[30.0, -94.0]]));

        $importer = new PlaceImporter(['construction']);
        $importer->add(json_encode(['osm_type' => 'way', 'osm_id' => 501, 'lat' => 30.03, 'lng' => -94.0, 'tags' => ['highway' => 'construction', 'construction' => 'motorway'], 'line' => $line]));
        $importer->add('{"osm_type":"node","osm_id":502,"lat":30.1,"lng":-94.1,"tags":{"amenity":"fuel","brand":"Shell"}}');
        $importer->flush();

        $summary = $importer->summary();
        self::assertSame(1, $summary['categories']['construction']);
        self::assertSame(1, $summary['skipped'], 'fuel was not asked for');

        $row = Database::connection()->query("SELECT category, tags FROM places WHERE osm_type = 'way' AND osm_id = 501")->fetch();
        self::assertSame('construction', $row['category']);
        self::assertCount(PlaceImporter::LINE_POINTS, json_decode($row['tags'], true)['_line']);
        self::assertSame(0, (int) Database::connection()->query("SELECT COUNT(*) FROM places WHERE osm_id = 502")->fetchColumn());
    }

    public function testDeletingMissingPlacesCanBeLimitedToSomeCategories(): void
    {
        $importer = new PlaceImporter();
        $importer->add('{"osm_type":"node","osm_id":601,"lat":30.1,"lng":-94.1,"tags":{"amenity":"fuel"}}');
        $importer->add('{"osm_type":"node","osm_id":602,"lat":30.2,"lng":-94.2,"tags":{"highway":"motorway_junction","ref":"9"}}');
        $importer->flush();
        Database::connection()->exec("UPDATE places SET updated_at = '2020-01-01 00:00:00' WHERE osm_id IN (601, 602)");

        self::assertSame(1, Place::deleteNotUpdatedSince('2021-01-01 00:00:00', ['junction']));
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM places WHERE osm_id = 601')->fetchColumn(), 'fuel left alone');
        self::assertSame(0, Place::deleteNotUpdatedSince('2021-01-01 00:00:00', []));
    }

    public function testReimportingUpdatesInsteadOfDuplicating(): void
    {
        $lines = [
            '{"osm_type":"node","osm_id":11,"lat":40.76,"lng":-111.89,"tags":{"amenity":"fuel","brand":"Maverik","name":"Maverik"}}',
            '{"osm_type":"way","osm_id":11,"lat":40.70,"lng":-111.80,"tags":{"tourism":"camp_site","name":"Camp"}}',
            '{"osm_type":"node","osm_id":12,"lat":40.71,"lng":-111.81,"tags":{"amenity":"bank"}}',
            'not json',
        ];

        foreach ([1, 2] as $run) {
            $importer = new PlaceImporter();
            array_map($importer->add(...), $lines);
            $importer->flush();
            self::assertSame(['lines' => 4, 'skipped' => 2], array_intersect_key($importer->summary(), ['lines' => 0, 'skipped' => 0]), "run {$run}");
        }

        self::assertSame(2, (int) Database::connection()->query('SELECT COUNT(*) FROM places')->fetchColumn());
        self::assertSame(1, Place::countsByCategory()['fuel']);

        // Found through the spatial index, by box and category.
        $found = Place::inBox([-111.9, 40.75, -111.88, 40.77], ['fuel', 'campground']);
        self::assertCount(1, $found);
        self::assertSame('Maverik', $found[0]['name']);
        self::assertSame(['amenity' => 'fuel', 'brand' => 'Maverik', 'name' => 'Maverik'], $found[0]['tags']);
    }

    public function testNamedLandmarksOnly(): void
    {
        $named = static fn (array $tags): array => $tags + ['name' => 'Somewhere'];

        foreach ([
            ['tourism' => 'attraction'], ['tourism' => 'museum'], ['tourism' => 'viewpoint'],
            ['historic' => 'monument'], ['historic' => 'memorial'], ['historic' => 'battlefield'], ['historic' => 'fort'], ['historic' => 'ruins'],
            ['natural' => 'peak'], ['natural' => 'waterfall'], ['natural' => 'arch'], ['natural' => 'hot_spring'],
            ['natural' => 'water', 'water' => 'lake'], ['natural' => 'water', 'water' => 'reservoir'], ['landuse' => 'reservoir'],
        ] as $tags) {
            self::assertSame('landmark', PlaceImporter::category($named($tags)), (string) json_encode($tags));
            self::assertNull(PlaceImporter::category($tags), 'Unnamed: ' . json_encode($tags));
        }

        // Older tagging: a bare natural=water counts when its name says lake or reservoir.
        self::assertSame('landmark', PlaceImporter::category(['natural' => 'water', 'name' => 'Silver Lake']));
        self::assertSame('lake', PlaceImporter::landmarkKind(['natural' => 'water', 'name' => 'Silver Lake']));
        self::assertNull(PlaceImporter::category(['natural' => 'water', 'name' => 'Jordan River']));
        self::assertNull(PlaceImporter::category(['natural' => 'water', 'water' => 'pond', 'name' => 'Duck Pond']));
        self::assertNull(PlaceImporter::category(['historic' => 'wayside_cross', 'name' => 'Cross']));

        // The other categories win: a museum café is food; a private site stays out.
        self::assertSame('food', PlaceImporter::category(['amenity' => 'cafe', 'tourism' => 'museum', 'name' => 'Museum Café']));
        self::assertNull(PlaceImporter::category(['tourism' => 'attraction', 'access' => 'private', 'name' => 'Private']));

        self::assertSame('hot spring', PlaceImporter::landmarkKind(['natural' => 'hot_spring']));
        self::assertSame('peak', PlaceImporter::landmarkKind(['natural' => 'peak']));
    }

    public function testLandmarksReimportWithoutDuplicates(): void
    {
        $lines = [
            '{"osm_type":"node","osm_id":21,"lat":40.39,"lng":-111.65,"tags":{"natural":"peak","name":"Mount Timpanogos","ele":"3581"}}',
            '{"osm_type":"relation","osm_id":22,"lat":40.64,"lng":-111.43,"tags":{"natural":"water","water":"reservoir","name":"Jordanelle Reservoir"}}',
            '{"osm_type":"node","osm_id":23,"lat":40.64,"lng":-111.43,"tags":{"natural":"peak"}}',
        ];

        foreach ([1, 2] as $run) {
            $importer = new PlaceImporter();

            foreach ($lines as $line) {
                $importer->add($line);
            }

            $importer->flush();
            self::assertSame(2, $importer->summary()['categories']['landmark'], "run {$run}");
        }

        self::assertSame(2, Place::countsByCategory()['landmark']);
        self::assertSame(['peak' => 1, 'reservoir' => 1], Place::landmarkCountsByKind());
        self::assertCount(1, Place::inBox([-111.7, 40.3, -111.6, 40.4], [Place::LANDMARK]));
    }
}
