<?php

namespace Keel\App\Services\Places;

use Keel\App\Models\Place;
use Keel\Core\Database;

/**
 * Turns the JSON lines scripts/places/extract_places.py writes into rows of the places table.
 *
 * Categories, one per OSM object:
 *   truck_stop    amenity=fuel with hgv=yes/designated or fuel:HGV_diesel=yes, or
 *                 highway=services with hgv=yes/designated
 *   fuel          amenity=fuel
 *   food          amenity=restaurant, fast_food or cafe
 *   rest_area     highway=rest_area or highway=services, or a state welcome center
 *                 (tourism=information, an office, named "Welcome Center", "Travel Information
 *                 Center" and the like)
 *   campground    tourism=camp_site or caravan_site
 *   dump_station  amenity=sanitary_dump_station
 *   junction      highway=motorway_junction with a ref (an exit number): gives truck stops their exit
 *   construction  highway=construction on a road (motorway down to tertiary, links, or unnamed
 *                 class), or one of those roads tagged construction=*: Look Ahead's "reported
 *                 construction". The extractor sends a simplified line, kept in tags._line.
 *   landmark      named only: tourism=attraction, museum or viewpoint; historic=monument,
 *                 memorial, battlefield, fort or ruins; natural=peak, waterfall, arch or
 *                 hot_spring; a lake or reservoir (natural=water with water=lake/reservoir,
 *                 landuse=reservoir, or natural=water named "... Lake"/"... Reservoir")
 * Places tagged access=private or access=no are left out: nobody passing can use them (a
 * road under construction is often closed, so that rule is not applied to it). The other
 * categories win over landmark: a museum that is also a restaurant stays food.
 */
class PlaceImporter
{
    private const BATCH = 500;

    private const FOOD = ['restaurant', 'fast_food', 'cafe'];
    private const HGV_YES = ['yes', 'designated'];

    /** Road classes whose construction Look Ahead reports. Housing estates and paths are left out. */
    public const CONSTRUCTION_ROADS = [
        'motorway', 'trunk', 'primary', 'secondary', 'tertiary',
        'motorway_link', 'trunk_link', 'primary_link', 'secondary_link', 'tertiary_link',
    ];

    /** construction=* values on an open road that mean work on it (not "no", not a footway). */
    private const CONSTRUCTION_VALUES = ['yes', 'minor', 'major', 'widening', 'bridge', 'resurfacing'];

    /** At most this many points of a construction line are kept. */
    public const LINE_POINTS = 24;

    /** Tag => values that make a landmark, each with the kind it is called. */
    private const LANDMARK_TAGS = [
        'tourism' => ['attraction' => 'attraction', 'museum' => 'museum', 'viewpoint' => 'viewpoint'],
        'historic' => ['monument' => 'monument', 'memorial' => 'memorial', 'battlefield' => 'battlefield', 'fort' => 'fort', 'ruins' => 'ruins'],
        'natural' => ['peak' => 'peak', 'waterfall' => 'waterfall', 'arch' => 'arch', 'hot_spring' => 'hot spring'],
    ];

    /**
     * What kind of landmark a set of tags is ("peak", "lake", "museum"), or null when it is not
     * one. Says nothing about the name: category() requires one.
     */
    public static function landmarkKind(array $tags): ?string
    {
        foreach (self::LANDMARK_TAGS as $key => $values) {
            $value = $tags[$key] ?? null;

            if (is_string($value) && isset($values[$value])) {
                return $values[$value];
            }
        }

        $water = $tags['water'] ?? null;

        if (($tags['natural'] ?? null) === 'water' && in_array($water, ['lake', 'reservoir'], true)) {
            return $water;
        }

        if (($tags['landuse'] ?? null) === 'reservoir') {
            return 'reservoir';
        }

        // Older tagging: a bare natural=water whose name says what it is.
        if (($tags['natural'] ?? null) === 'water' && $water === null && preg_match('/\b(lake|reservoir)\b/i', (string) ($tags['name'] ?? ''), $match)) {
            return strtolower($match[1]);
        }

        return null;
    }

    /** @var array<string, int> */
    private array $counts;

    private array $batch = [];
    private int $lines = 0;
    private int $skipped = 0;

    /** @var list<string>|null only these categories are written (import_places.php --only) */
    private ?array $only;

    /** @param list<string>|null $only write only these categories; the rest are counted as skipped */
    public function __construct(?array $only = null)
    {
        $this->counts = array_fill_keys(Place::CATEGORIES, 0);
        $this->only = $only;
    }

    /** The category for a set of OSM tags, or null when it is not one Look Ahead shows. */
    public static function category(array $tags): ?string
    {
        $amenity = $tags['amenity'] ?? null;
        $highway = $tags['highway'] ?? null;
        $tourism = $tags['tourism'] ?? null;
        $hgv = in_array($tags['hgv'] ?? null, self::HGV_YES, true);

        if ($highway === 'motorway_junction') {
            return trim((string) ($tags['ref'] ?? $tags['junction:ref'] ?? '')) !== '' ? Place::JUNCTION : null;
        }

        if (self::isConstruction($tags)) {
            return Place::CONSTRUCTION;
        }

        if (in_array($tags['access'] ?? null, ['private', 'no'], true)) {
            return null;
        }

        if ($amenity === 'fuel') {
            return $hgv || ($tags['fuel:HGV_diesel'] ?? null) === 'yes' ? Place::TRUCK_STOP : Place::FUEL;
        }

        if ($highway === 'services' && $hgv) {
            return Place::TRUCK_STOP;
        }

        return match (true) {
            in_array($amenity, self::FOOD, true) => Place::FOOD,
            $highway === 'rest_area', $highway === 'services', self::isWelcomeCenter($tags) => Place::REST_AREA,
            in_array($tourism, ['camp_site', 'caravan_site'], true) => Place::CAMPGROUND,
            $amenity === 'sanitary_dump_station' => Place::DUMP_STATION,
            trim((string) ($tags['name'] ?? '')) !== '' && self::landmarkKind($tags) !== null => Place::LANDMARK,
            default => null,
        };
    }

    /** A state welcome center: an information office named as one (extract_places.py's WELCOME_NAME). */
    public static function isWelcomeCenter(array $tags): bool
    {
        return ($tags['tourism'] ?? null) === 'information'
            && in_array($tags['information'] ?? null, ['office', 'visitor_centre'], true)
            && preg_match('/welcome cent(er|re)|(travel|tourist|state) information cent(er|re)|safety rest area/i', (string) ($tags['name'] ?? '')) === 1;
    }

    /**
     * A road being built (highway=construction, of a class that matters to a driver), or an
     * open road of such a class tagged as under construction.
     */
    public static function isConstruction(array $tags): bool
    {
        $highway = $tags['highway'] ?? null;
        $construction = $tags['construction'] ?? null;

        if ($highway === 'construction') {
            // Unspecified ("yes", or no class) counts: most new roads are tagged that way.
            return $construction === null || $construction === 'yes' || in_array($construction, self::CONSTRUCTION_ROADS, true);
        }

        return in_array($highway, self::CONSTRUCTION_ROADS, true)
            && (in_array($construction, self::CONSTRUCTION_VALUES, true) || in_array($construction, self::CONSTRUCTION_ROADS, true));
    }

    /** A junction's exit number as signs show it ("155", "12A"); the first of several. */
    public static function exitNumber(array $tags): ?string
    {
        $ref = trim((string) ($tags['ref'] ?? $tags['junction:ref'] ?? ''));

        if ($ref === '') {
            return null;
        }

        $first = trim(preg_split('/\s*;\s*/', $ref)[0]);

        return $first === '' ? null : mb_substr($first, 0, 12);
    }

    /**
     * The extractor's line for a construction way, cut to LINE_POINTS points (both ends kept),
     * as [lat, lng] pairs; null when it isn't one.
     *
     * @return list<array{0: float, 1: float}>|null
     */
    public static function simplifyLine(mixed $line): ?array
    {
        if (!is_array($line)) {
            return null;
        }

        $points = array_values(array_filter($line, static fn (mixed $point): bool => is_array($point) && count($point) === 2
            && is_numeric($point[0]) && is_numeric($point[1]) && abs((float) $point[0]) <= 90 && abs((float) $point[1]) <= 180));

        if (count($points) < 2) {
            return null;
        }

        $count = count($points);
        $keep = min($count, self::LINE_POINTS);
        $result = [];

        for ($i = 0; $i < $keep; $i++) {
            $point = $points[(int) round($i * ($count - 1) / ($keep - 1))];
            $result[] = [round((float) $point[0], 6), round((float) $point[1], 6)];
        }

        return $result;
    }

    /** One line of extractor output. Bad or unwanted lines are counted as skipped. */
    public function add(string $line): void
    {
        $line = trim($line);

        if ($line === '') {
            return;
        }

        $this->lines++;
        $data = json_decode($line, true);
        $tags = is_array($data['tags'] ?? null) ? array_map('strval', $data['tags']) : null;
        $category = $tags === null ? null : self::category($tags);

        if ($category === null
            || ($this->only !== null && !in_array($category, $this->only, true))
            || !in_array($data['osm_type'] ?? null, ['node', 'way', 'relation'], true)
            || !is_int($data['osm_id'] ?? null)
            || !is_numeric($data['lat'] ?? null) || abs((float) $data['lat']) > 90
            || !is_numeric($data['lng'] ?? null) || abs((float) $data['lng']) > 180) {
            $this->skipped++;
            return;
        }

        $text = static fn (?string $value): ?string => $value === null || trim($value) === '' ? null : mb_substr(trim($value), 0, 200);

        if ($category === Place::CONSTRUCTION) {
            // Where along the road the work is: the line, or at least the one point.
            $tags['_line'] = self::simplifyLine($data['line'] ?? null) ?? [[round((float) $data['lat'], 6), round((float) $data['lng'], 6)]];
        }

        $this->batch[] = [
            'osm_type' => $data['osm_type'],
            'osm_id' => $data['osm_id'],
            'category' => $category,
            'name' => $text($tags['name'] ?? null),
            'brand' => $text($tags['brand'] ?? null),
            'lat' => (float) $data['lat'],
            'lng' => (float) $data['lng'],
            'tags' => $tags,
        ];
        $this->counts[$category]++;

        if (count($this->batch) >= self::BATCH) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->batch === []) {
            return;
        }

        $connection = Database::connection();
        $connection->beginTransaction();

        try {
            Place::upsertMany($this->batch);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        $this->batch = [];
    }

    /** @return array{lines: int, skipped: int, categories: array<string, int>} what this run imported */
    public function summary(): array
    {
        return ['lines' => $this->lines, 'skipped' => $this->skipped, 'categories' => $this->counts];
    }
}
