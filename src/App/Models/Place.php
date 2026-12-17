<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * A place from OpenStreetMap that Look Ahead can show along a route (see
 * database/migrations/020_create_places_table.sql). Public map data: not per user.
 */
class Place
{
    public const FUEL = 'fuel';
    public const FOOD = 'food';
    public const REST_AREA = 'rest_area';
    public const CAMPGROUND = 'campground';
    public const DUMP_STATION = 'dump_station';
    public const TRUCK_STOP = 'truck_stop';
    /** Named attractions, monuments, peaks, lakes and the like: Road Battle's, never Look Ahead's. */
    public const LANDMARK = 'landmark';
    /** A numbered motorway exit (OSM highway=motorway_junction): where a truck stop's exit number comes from. */
    public const JUNCTION = 'junction';
    /** A road OpenStreetMap has as under construction; tags._line is its simplified line. */
    public const CONSTRUCTION = 'construction';
    public const CATEGORIES = [self::FUEL, self::FOOD, self::REST_AREA, self::CAMPGROUND, self::DUMP_STATION, self::TRUCK_STOP, self::LANDMARK, self::JUNCTION, self::CONSTRUCTION];

    /** One place by its OpenStreetMap object ("node", 123), tags decoded, or null. */
    public static function findByOsm(string $osmType, int $osmId): ?array
    {
        $statement = Database::connection()->prepare('SELECT id, osm_type, osm_id, category, name, brand, lat, lng, tags FROM places WHERE osm_type = ? AND osm_id = ? LIMIT 1');
        $statement->execute([$osmType, $osmId]);
        $row = $statement->fetch();

        if (!$row) {
            return null;
        }

        $row['id'] = (int) $row['id'];
        $row['osm_id'] = (int) $row['osm_id'];
        $row['lat'] = (float) $row['lat'];
        $row['lng'] = (float) $row['lng'];
        $row['tags'] = json_decode((string) $row['tags'], true) ?: [];

        return $row;
    }

    /**
     * Inserts or updates places by (osm_type, osm_id), in one statement.
     *
     * @param list<array{osm_type: string, osm_id: int, category: string, name: ?string, brand: ?string, lat: float, lng: float, tags: array}> $places
     * Every row written gets updated_at = now, changed or not, so an import can tell which rows
     * it saw (deleteNotUpdatedSince).
     *
     * @return int rows written (MariaDB counts an update as 2)
     */
    public static function upsertMany(array $places): int
    {
        if ($places === []) {
            return 0;
        }

        $rows = [];
        $values = [];

        foreach ($places as $place) {
            $rows[] = '(?, ?, ?, ?, ?, ?, ?, ST_GeomFromText(?, 4326), ?)';
            $lat = round((float) $place['lat'], 7);
            $lng = round((float) $place['lng'], 7);
            array_push(
                $values,
                $place['osm_type'],
                (int) $place['osm_id'],
                $place['category'],
                $place['name'],
                $place['brand'],
                $lat,
                $lng,
                sprintf('POINT(%.7F %.7F)', $lng, $lat),
                json_encode((object) $place['tags'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            );
        }

        $statement = Database::connection()->prepare(
            'INSERT INTO places (osm_type, osm_id, category, name, brand, lat, lng, location, tags) VALUES '
            . implode(', ', $rows)
            . ' ON DUPLICATE KEY UPDATE category = VALUES(category), name = VALUES(name), brand = VALUES(brand),
                lat = VALUES(lat), lng = VALUES(lng), location = VALUES(location), tags = VALUES(tags),
                updated_at = NOW()'
        );
        $statement->execute($values);

        return $statement->rowCount();
    }

    /**
     * Places of the given categories inside a box, found through the spatial index.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $box [minLng, minLat, maxLng, maxLat]
     * @param list<string> $categories
     * @return list<array> rows with tags decoded
     */
    public static function inBox(array $box, array $categories): array
    {
        $categories = array_values(array_intersect($categories, self::CATEGORIES));

        if ($categories === []) {
            return [];
        }

        [$minLng, $minLat, $maxLng, $maxLat] = $box;
        $polygon = sprintf(
            'POLYGON((%1$.7F %2$.7F, %3$.7F %2$.7F, %3$.7F %4$.7F, %1$.7F %4$.7F, %1$.7F %2$.7F))',
            $minLng,
            $minLat,
            $maxLng,
            $maxLat,
        );

        // IGNORE INDEX (idx_category): with enough rows MariaDB 10.11 pairs the spatial range
        // with a rowid filter built from idx_category, and that plan fails with error 1207
        // ("Update locks cannot be acquired during a READ UNCOMMITTED transaction"). The spatial
        // index alone is the right plan for a box this size anyway.
        $statement = Database::connection()->prepare(
            'SELECT id, osm_type, osm_id, category, name, brand, lat, lng, tags FROM places IGNORE INDEX (idx_category)
             WHERE MBRContains(ST_GeomFromText(?, 4326), location)
               AND category IN (' . implode(', ', array_fill(0, count($categories), '?')) . ')'
        );
        $statement->execute([$polygon, ...$categories]);

        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['osm_id'] = (int) $row['osm_id'];
            $row['lat'] = (float) $row['lat'];
            $row['lng'] = (float) $row['lng'];
            $row['tags'] = json_decode((string) $row['tags'], true) ?: [];

            return $row;
        }, $statement->fetchAll());
    }

    /** @return array<string, int> category => rows */
    public static function countsByCategory(): array
    {
        $counts = array_fill_keys(self::CATEGORIES, 0);

        foreach (Database::connection()->query('SELECT category, COUNT(*) AS n FROM places GROUP BY category')->fetchAll() as $row) {
            $counts[$row['category']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Landmarks by kind (PlaceImporter::landmarkKind), for the import report.
     *
     * @return array<string, int>
     */
    public static function landmarkCountsByKind(): array
    {
        $counts = [];
        $statement = Database::connection()->query("SELECT tags FROM places WHERE category = 'landmark'");

        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $tags) {
            $kind = \Keel\App\Services\Places\PlaceImporter::landmarkKind(json_decode((string) $tags, true) ?: []) ?? 'other';
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        }

        arsort($counts);

        return $counts;
    }

    /**
     * Deletes rows the last import did not see (closed or retagged places). Returns how many.
     *
     * @param list<string>|null $categories only rows of these (an import with --only)
     */
    public static function deleteNotUpdatedSince(string $since, ?array $categories = null): int
    {
        $categories = $categories === null ? null : array_values(array_intersect($categories, self::CATEGORIES));

        if ($categories === []) {
            return 0;
        }

        $statement = Database::connection()->prepare('DELETE FROM places WHERE updated_at < ?'
            . ($categories === null ? '' : ' AND category IN (' . implode(', ', array_fill(0, count($categories), '?')) . ')'));
        $statement->execute([$since, ...($categories ?? [])]);

        return $statement->rowCount();
    }
}
