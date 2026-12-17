<?php

namespace Keel\App\Services\LookAhead;

use Keel\App\Models\NavigationSession;
use Keel\App\Models\OvernightStop;
use Keel\App\Models\Place;
use Keel\App\Models\Vehicle;
use Keel\App\Models\VehicleType;
use Keel\App\Services\Http\HttpClient;
use Keel\App\Services\Overnight\OvernightSearch;
use Keel\App\Services\Overnight\OvernightSource;
use Keel\App\Services\Places\PlaceImporter;
use Keel\App\Services\RestAreas\RestAreaService;
use Keel\App\Services\Routing\RouteExplainer;
use Keel\App\Services\Traffic\TrafficIncident;
use Keel\App\Services\Traffic\TrafficProvider;
use Keel\App\Services\Units;
use Keel\App\Services\Weather\WeatherEvent;
use Keel\App\Services\Weather\WeatherProvider;
use Keel\App\Services\Weather\WeatherSample;
use Keel\Core\Env;

/**
 * Look Ahead: what is coming on the next 100 miles of a route, in one list ordered by distance.
 * Places and fuel gaps (from the places table), weather at the time the vehicle gets there,
 * traffic incidents on the route, and the destination.
 *
 * Every source can fail on its own. A failure costs that source's items and adds "Some info
 * unavailable"; it never fails the request, so routing and navigation never wait on it for
 * longer than the time budget.
 *
 * Wording rules: nothing here says a place or road suits the vehicle. Where OpenStreetMap
 * says large vehicles are welcome, the most it says is "likely".
 *
 * Each item: id, kind, icon, title, detail, distance_ahead_m (from where the list was asked
 * for), along_m (from the start of the route), eta (ISO 8601), lat, lng, severity (info,
 * notice, warning), source, spoken: what the voice says before "in about 40 miles", or
 * null for items that are never spoken, and label: one to three words for the driving view's
 * Up Next strip ("Love's · Exit 155", "Road work"). Truck stops and fuel also carry brand
 * (a known chain's short name, else OSM's brand) and, off a motorway, exit (the number).
 *
 * Truck stops by brand: a fuel station of a known travel center chain (TravelCenters) is a
 * truck stop here even without OSM's hgv tag. Construction: TomTom's road work when traffic
 * is on, and OSM's roads under construction along the route ("Reported construction", always
 * said to be from OpenStreetMap and possibly outdated).
 *
 * Overnight stops (overnight_stops) whose RV hookups are confirmed, by an admin or by three
 * users, are items of their own (kind overnight) when an overnight source is given. A stop that
 * is also a listed place (a Love's with hookups) replaces that place's item and keeps its exit.
 * Unconfirmed hookups are never an item: they would read as confirmed.
 *
 * Rest areas (with service plazas and welcome centers) come only from RestAreaService: those
 * that serve the route's direction of travel, checked against the road network. One whose
 * direction isn't confirmed is never an item, and with no rest area service given there are
 * none. Each says how far the next one in the same direction is (next_m, spoken_after), the
 * first one past the window is included so the strip always has the next, and a stretch of 100
 * miles or more with none is a rest_gap item.
 */
class LookAheadService
{
    public const WINDOW_M = 100 * RouteLine::METRES_PER_MILE;

    /** Weather is checked about this often along the route (10 mi). */
    public const WEATHER_SPACING_M = 10 * RouteLine::METRES_PER_MILE;

    /** An incident counts as on the route within this distance of it. */
    public const TRAFFIC_NEAR_M = 100.0;

    /**
     * Incidents of one type on one road this close along the route (gap between the stretches
     * of route they cover) are one item: TomTom lists each direction and segment of a closure
     * on its own.
     */
    public const TRAFFIC_MERGE_M = 300.0;

    public const PLANNING = 'planning';
    public const NAVIGATION = 'navigation';

    public const SOME_UNAVAILABLE = 'Some info unavailable';

    private const SEVERITY_RANK = ['info' => 0, 'notice' => 1, 'warning' => 2];

    private const PLACE_LABELS = [
        Place::FUEL => 'Fuel station',
        Place::TRUCK_STOP => 'Truck stop',
        Place::FOOD => 'Food',
        Place::REST_AREA => 'Rest area',
        Place::CAMPGROUND => 'Campground',
        Place::DUMP_STATION => 'RV dump station',
    ];

    private const PLACE_ICONS = [
        Place::FUEL => '⛽',
        Place::TRUCK_STOP => '🚛',
        Place::FOOD => '🍴',
        Place::REST_AREA => '🅿️',
        Place::CAMPGROUND => '🏕️',
        Place::DUMP_STATION => '🚐',
    ];

    private const INCIDENTS = [
        TrafficIncident::CLOSURE => ['⛔', 'Road closed', 'warning', 'Road closure reported'],
        TrafficIncident::ACCIDENT => ['💥', 'Accident', 'warning', 'Accident reported'],
        TrafficIncident::CONSTRUCTION => ['🚧', 'Road work', 'notice', 'Road work'],
        TrafficIncident::LANE_RESTRICTION => ['⚠️', 'Lane closed', 'notice', null],
    ];

    /** One place of a kind per bin this long, so a city does not fill the list. */
    private const THIN_M = [
        Place::FUEL => 5 * RouteLine::METRES_PER_MILE,
        Place::FOOD => 10 * RouteLine::METRES_PER_MILE,
        Place::CAMPGROUND => 5 * RouteLine::METRES_PER_MILE,
        Place::TRUCK_STOP => 1 * RouteLine::METRES_PER_MILE,
    ];

    /** Two stops this close along the route are the same exit. */
    private const BESIDE_M = 0.5 * RouteLine::METRES_PER_MILE;

    /** A place name up to this long can be the Up Next label ("Tiger Truck Stop"); longer ones aren't glanceable. */
    private const LABEL_NAME_MAX = 22;

    /** A stop at least this far off the route can have an exit number; nearer, it is on the road itself. */
    private const EXIT_MIN_OFFSET_M = 60.0;

    /** Its exit is a numbered junction up to this far before it along the route (about 2 miles)... */
    private const EXIT_BEFORE_M = 3200.0;

    /** ...or this far after it (a stop just short of its own ramp). */
    private const EXIT_AFTER_M = 800.0;

    /** A road under construction counts as the route's own road within this distance of it... */
    private const CONSTRUCTION_ON_ROAD_M = 25.0;

    /** ...and a new road being built as beside the route within this, along at least CONSTRUCTION_MIN_M. */
    private const CONSTRUCTION_BESIDE_M = 40.0;

    private const CONSTRUCTION_MIN_M = 100.0;

    /** Construction this close along the route (gap between stretches) is one item. */
    private const CONSTRUCTION_MERGE_M = 800.0;

    private CorridorService $corridor;
    private WeatherProvider $weather;
    private TrafficProvider $traffic;
    private ?OvernightSource $overnight;
    private ?RestAreaService $restAreas;

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $now;

    public function __construct(
        ?CorridorService $corridor = null,
        ?WeatherProvider $weather = null,
        ?TrafficProvider $traffic = null,
        ?\Closure $now = null,
        ?OvernightSource $overnight = null,
        ?RestAreaService $restAreas = null,
    ) {
        // One client for both, so traffic requests keep moving while the weather is waited on.
        $http = new HttpClient();
        $this->corridor = $corridor ?? new CorridorService(LookAheadProviders::places());
        $this->weather = $weather ?? LookAheadProviders::weather([], $http);
        $this->traffic = $traffic ?? LookAheadProviders::traffic([], $http);
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        // None unless given: a plan and a drive pass LookAheadProviders::overnight().
        $this->overnight = $overnight;
        // None unless given: without the direction check no rest area may be shown.
        $this->restAreas = $restAreas;
    }

    /**
     * Look Ahead from $fromM along $line.
     *
     * Weather and traffic run at the same time, each against its own deadline
     * (weather_deadline, traffic_deadline; or one 'deadline' for both): traffic is started
     * first and comes in while places and weather are worked out, so a slow weather service
     * costs only the weather. With 'traffic' => false (a drive refresh between traffic
     * refreshes) traffic is not asked at all and the answer says traffic.refreshed false.
     *
     * @param array{vehicle_type: string, unit_system: string, user_id: int, destination: string, mode: string, weather_deadline?: float, traffic_deadline?: float, deadline?: float, traffic?: bool} $context
     * @return array{items: list<array>, weather: array, traffic: array, places: array, notes: list<string>, from_m: float, to_m: float}
     */
    public function build(RouteLine $line, float $fromM, array $context): array
    {
        $fromM = max(0.0, min($line->total, $fromM));
        $toM = min($line->total, $fromM + self::WINDOW_M);
        $units = Units::normalizeSystem($context['unit_system']);
        $large = VehicleType::isLarge($context['vehicle_type']);
        $departure = ($this->now)();
        $weatherDeadline = (float) ($context['weather_deadline'] ?? $context['deadline']);
        $trafficDeadline = (float) ($context['traffic_deadline'] ?? $context['deadline']);
        $language = Units::directionsLanguage($units);
        $items = [];

        // Traffic first, without waiting: only where the provider is set up and, during a drive,
        // licensed for it.
        $trafficAllowed = $this->traffic->enabled() && ($context['mode'] !== self::NAVIGATION || $this->traffic->allowedInNavigation());
        $trafficWanted = $trafficAllowed && ($context['traffic'] ?? true);
        $boxes = [];

        if ($trafficWanted) {
            try {
                $boxes = self::trafficBoxes($line, $fromM, $toM);
                $this->traffic->prefetch($boxes, $context['user_id'], $language, $trafficDeadline);
            } catch (\Throwable $exception) {
                error_log('[Keel] Look Ahead: traffic failed to start: ' . $exception->getMessage());
            }
        }

        // Places and fuel gaps.
        $places = ['available' => true];

        try {
            $items = [...$items, ...$this->placeItems($line, $fromM, $toM, $large, $units), ...$this->constructionItems($line, $fromM, $toM, $units)];
        } catch (\Throwable $exception) {
            error_log('[Keel] Look Ahead: places failed: ' . $exception->getMessage());
            $places['available'] = false;
        }

        // Overnight stops with confirmed RV hookups: on their own, so a failure costs only them.
        if ($this->overnight !== null && $places['available']) {
            try {
                $items = $this->withOvernight($items, $line, $fromM, $toM);
            } catch (\Throwable $exception) {
                error_log('[Keel] Look Ahead: overnight stops failed: ' . $exception->getMessage());
            }
        }

        // Rest areas for the direction of travel: on their own, so a failure costs only them.
        if ($places['available']) {
            try {
                $items = [...$items, ...$this->restAreaItems($context['rest_areas'] ?? null, $line, (array) ($context['route'] ?? []), $fromM, $toM, $units)];
            } catch (\Throwable $exception) {
                error_log('[Keel] Look Ahead: rest areas failed: ' . $exception->getMessage());
            }
        }

        // Weather.
        $weatherReport = null;

        try {
            $samples = $this->samples($line, $fromM, $toM, $departure);
            $weatherReport = $this->weather->forecast($samples, $context['vehicle_type'], $units, $weatherDeadline);

            foreach ($weatherReport->events as $event) {
                $item = $this->weatherItem($event, $line, $fromM, $toM);

                if ($item !== null) {
                    $items[] = $item;
                }
            }
        } catch (\Throwable $exception) {
            error_log('[Keel] Look Ahead: weather failed: ' . $exception->getMessage());
        }

        $weather = [
            'enabled' => $weatherReport?->enabled ?? true,
            'available' => $weatherReport !== null && ($weatherReport->available || !$weatherReport->enabled),
        ];

        // Traffic: collect what was started above (by now it has usually all come in).
        $traffic = ['enabled' => $trafficAllowed, 'available' => true, 'refreshed' => $trafficWanted, 'attribution' => null];

        if ($trafficWanted) {
            try {
                $report = $this->traffic->incidents($boxes, $context['user_id'], $language, $trafficDeadline);
                $traffic['available'] = $report->available;
                $traffic['attribution'] = $report->attribution;
                $items = [...$items, ...$this->incidentItems($report->incidents, $line, $fromM, $toM)];
            } catch (\Throwable $exception) {
                error_log('[Keel] Look Ahead: traffic failed: ' . $exception->getMessage());
                $traffic['available'] = false;
            }
        }

        // The destination, however far.
        [$endLat, $endLng] = $line->pointAt($line->total);
        $items[] = $this->item('destination', '🏁', (string) $context['destination'], 'Your destination.', 'info', 'Waypoint', $line->total, $endLat, $endLng, 'destination');

        foreach ($items as &$item) {
            // The Up Next strip's one to three words, where an item has not set its own.
            $item['label'] ??= $item['kind'] === 'destination' ? 'Destination' : $item['title'];
            $item['distance_ahead_m'] = round(max(0.0, $item['along_m'] - $fromM), 1);
            $item['eta'] = $departure->modify('+' . (int) round($line->timeAt($item['along_m']) - $line->timeAt($fromM)) . ' seconds')->format(DATE_ATOM);
            $item['along_m'] = round($item['along_m'], 1);
        }
        unset($item);

        usort($items, static fn (array $a, array $b): int => $a['along_m'] <=> $b['along_m']
            ?: self::SEVERITY_RANK[$b['severity']] <=> self::SEVERITY_RANK[$a['severity']]);

        $weather += self::summary(array_filter($items, static fn (array $item): bool => str_starts_with($item['kind'], 'weather')));
        $traffic += self::summary(array_filter($items, static fn (array $item): bool => isset(self::INCIDENTS[$item['kind']])));

        $complete = $places['available'] && $weather['available'] && $traffic['available'];

        return [
            'items' => array_values($items),
            'weather' => $weather,
            'traffic' => $traffic,
            'places' => $places,
            'notes' => $complete ? [] : [self::SOME_UNAVAILABLE],
            'from_m' => round($fromM, 1),
            'to_m' => round($toM, 1),
        ];
    }

    /**
     * Look Ahead for each option of a plan (RoutePlanner::plan(), maneuvers still in), from the
     * start of each route. Adds option['look_ahead'] with the items and the weather and traffic
     * summaries, and, where it is backed by data, one more "Why this route?" sentence: that the
     * option avoids a closure on the fastest route.
     */
    public function forPlan(array $plan, int $userId, string $destinationLabel): array
    {
        $context = [
            'vehicle_type' => (string) ($plan['vehicle']['type'] ?? 'car'),
            'unit_system' => (string) ($plan['unit_system'] ?? Units::IMPERIAL),
            'user_id' => $userId,
            'destination' => $destinationLabel,
            'mode' => self::PLANNING,
        ] + self::deadlines();

        $lines = [];

        foreach ($plan['options'] as $index => $option) {
            try {
                $lines[$index] = RouteLine::fromRoute($option);
            } catch (\Throwable $exception) {
                error_log('[Keel] Look Ahead: option failed: ' . $exception->getMessage());
            }
        }

        // Every option's traffic tiles go out at once, before any weather: the options share
        // most of them, and the provider fetches each tile once for this request.
        if ($this->traffic->enabled()) {
            $language = Units::directionsLanguage(Units::normalizeSystem($context['unit_system']));

            foreach ($lines as $line) {
                try {
                    $this->traffic->prefetch(self::trafficBoxes($line, 0.0, min($line->total, self::WINDOW_M)), $userId, $language, $context['traffic_deadline']);
                } catch (\Throwable $exception) {
                    error_log('[Keel] Look Ahead: traffic failed to start: ' . $exception->getMessage());
                }
            }
        }

        $closures = [];

        foreach ($plan['options'] as $index => $option) {
            try {
                if (!isset($lines[$index])) {
                    throw new \RuntimeException('The option has no usable line.');
                }

                $result = $this->build($lines[$index], 0.0, $context + ['route' => $option]);
            } catch (\Throwable $exception) {
                error_log('[Keel] Look Ahead: option failed: ' . $exception->getMessage());
                $result = ['items' => [], 'weather' => ['enabled' => true, 'available' => false] + self::summary([]), 'traffic' => ['enabled' => false, 'available' => true, 'attribution' => null] + self::summary([]), 'notes' => [self::SOME_UNAVAILABLE]];
            }

            $plan['options'][$index]['look_ahead'] = [
                'items' => $result['items'],
                'weather' => $result['weather'],
                'traffic' => $result['traffic'],
                'notes' => $result['notes'],
            ];
            $closures[$index] = array_values(array_filter($result['items'], static fn (array $item): bool => $item['kind'] === TrafficIncident::CLOSURE));
        }

        // Compared with the fastest route (always the first option), and only when the
        // traffic data for both came back: no data is not the same as no closure.
        $fastest = $plan['options'][0] ?? null;

        if ($fastest !== null && ($fastest['look_ahead']['traffic']['enabled'] ?? false)) {
            $explainer = new RouteExplainer($context['unit_system']);

            foreach ($plan['options'] as $index => $option) {
                if ($index === 0 || !$option['look_ahead']['traffic']['available'] || !$fastest['look_ahead']['traffic']['available'] || $closures[$index] !== []) {
                    continue;
                }

                $closure = $closures[0][0] ?? null;

                if ($closure !== null) {
                    $sentence = $explainer->avoidsClosure((float) $closure['distance_ahead_m'], $closure['id']);
                    $plan['options'][$index]['explanation'] = trim($option['explanation'] . ' ' . $sentence['text']);
                    $plan['options'][$index]['reasons'][] = ['code' => $sentence['code'], 'text' => $sentence['text']];
                }
            }
        }

        return $plan;
    }

    /**
     * Look Ahead for an active drive, from $progressM along its current route (the server's
     * copy, replaced on every reroute). The browser sends only the progress, never a position.
     *
     * @param array $session an active navigation_sessions row the user owns
     * @param bool $traffic false between the drive's traffic refreshes: places and weather only
     */
    public static function forSession(array $session, int $userId, float $progressM, bool $traffic = true): array
    {
        $route = NavigationSession::route($session);

        if ($route === null) {
            throw new \RuntimeException('The drive has no route.');
        }

        $vehicle = Vehicle::findForUser((int) $session['vehicle_id'], $userId);
        $preferences = NavigationSession::preferences($session);
        $injections = LookAheadProviders::simulationEnabled() ? NavigationSession::simulation($session) : [];
        $http = new HttpClient();
        $service = new self(
            new CorridorService(LookAheadProviders::places($injections)),
            LookAheadProviders::weather($injections, $http),
            LookAheadProviders::traffic($injections, $http),
            overnight: LookAheadProviders::overnight(),
        );

        $line = RouteLine::fromRoute($route);
        $restAreas = null;

        // The whole route's rest areas, worked out once per route and kept with the drive.
        try {
            $restAreas = LookAheadProviders::restAreas($injections)->forSession($session, $route, $line);
        } catch (\Throwable $exception) {
            error_log('[Keel] Look Ahead: rest areas failed: ' . $exception->getMessage());
        }

        return $service->build($line, $progressM, [
            'vehicle_type' => (string) ($vehicle['type'] ?? 'car'),
            'unit_system' => Units::normalizeSystem($preferences['unit_system'] ?? null),
            'user_id' => $userId,
            // The route ends at the stop on the way while there is one.
            'destination' => NavigationSession::headingToStop($session) ? NavigationSession::stop($session)['label'] : (string) $session['destination_label'],
            'mode' => self::NAVIGATION,
            'traffic' => $traffic,
            'route' => $route,
            'rest_areas' => $restAreas ?? ['rest_areas' => [], 'gaps' => []],
        ] + self::deadlines()) + [
            'progress_m' => round(min($line->total, $progressM), 1),
            'reroute_count' => (int) $session['reroute_count'],
            'simulated' => $injections !== [],
        ];
    }

    /** How many warnings, and the worst item (most severe, then nearest). */
    public static function summary(array $items): array
    {
        $worst = null;
        $warnings = 0;

        foreach ($items as $item) {
            $warnings += $item['severity'] === 'warning' ? 1 : 0;

            if ($worst === null || self::SEVERITY_RANK[$item['severity']] > self::SEVERITY_RANK[$worst['severity']]) {
                $worst = $item;
            }
        }

        return ['count' => count($items), 'warnings' => $warnings, 'worst' => $worst];
    }

    /**
     * Each source's own time budget, from now: WEATHER_TIMEOUT_MS (6000) and TRAFFIC_TIMEOUT_MS
     * (4000). They run side by side, so a request waits for the longer of the two at most, and a
     * plan shares them across all its options.
     *
     * @return array{weather_deadline: float, traffic_deadline: float}
     */
    public static function deadlines(): array
    {
        $now = microtime(true);

        return [
            'weather_deadline' => $now + self::budgetMs('WEATHER_TIMEOUT_MS', 6000) / 1000,
            'traffic_deadline' => $now + self::budgetMs('TRAFFIC_TIMEOUT_MS', 4000) / 1000,
        ];
    }

    private static function budgetMs(string $name, int $default): int
    {
        return max(500, min(30000, (int) Env::get($name, $default)));
    }

    /** The boxes along the window that traffic is asked about. */
    private static function trafficBoxes(RouteLine $line, float $fromM, float $toM): array
    {
        return array_column($line->chunks($fromM, $toM, 16000.0, self::TRAFFIC_NEAR_M * 2), 'box');
    }

    /** @return list<WeatherSample> about every 10 mi; fewer on a short route, never under two */
    public function samples(RouteLine $line, float $fromM, float $toM, \DateTimeImmutable $departure): array
    {
        $length = $toM - $fromM;
        $count = max(2, min(11, (int) ceil($length / self::WEATHER_SPACING_M) + 1));
        $spacing = $count > 1 ? $length / ($count - 1) : 0.0;
        $samples = [];

        for ($i = 0; $i < $count; $i++) {
            $along = $fromM + $spacing * $i;
            [$lat, $lng] = $line->pointAt($along);
            $samples[] = new WeatherSample(
                $along,
                $lat,
                $lng,
                $departure->modify('+' . (int) round($line->timeAt($along) - $line->timeAt($fromM)) . ' seconds'),
            );
        }

        return $samples;
    }

    /** @return list<array> */
    private function placeItems(RouteLine $line, float $fromM, float $toM, bool $large, string $units): array
    {
        $fuelCategories = [Place::FUEL, Place::TRUCK_STOP];
        $searchedTo = min($line->total, $toM + self::WINDOW_M);
        $fuel = $this->corridor->places($line, $fromM, $searchedTo, $fuelCategories);
        $others = $this->corridor->places($line, $fromM, $toM, [Place::FOOD, Place::REST_AREA, Place::CAMPGROUND, Place::DUMP_STATION]);
        $inWindow = array_filter($fuel, static fn (array $hit): bool => $hit['along_m'] <= $toM);
        $items = [];
        $bins = [];

        foreach ([...$inWindow, ...$others] as $hit) {
            $place = $hit['place'];
            // Services (highway=services) can be a chain's travel center too.
            $services = $place['category'] === Place::REST_AREA && ($place['tags']['highway'] ?? null) === 'services';
            $chain = in_array($place['category'], $fuelCategories, true) || $services ? TravelCenters::chain($place) : null;

            // Rest areas come from RestAreaService, direction checked; only a chain's travel
            // center mapped as services is taken here, as a truck stop.
            if ($place['category'] === Place::REST_AREA && !($services && $chain !== null)) {
                continue;
            }
            // A chain travel center, or a fuel station named as a truck stop, is a truck stop
            // here whatever OSM's hgv tags say.
            $category = match (true) {
                $place['category'] === Place::FUEL && ($chain !== null || TravelCenters::namedAsTruckStop($place)) => Place::TRUCK_STOP,
                $services && $chain !== null => Place::TRUCK_STOP,
                default => $place['category'],
            };
            $sellsFuel = CorridorService::sellsFuel($place);

            // Truck services with no fuel only matter to a large vehicle.
            if ($category === Place::TRUCK_STOP && !$sellsFuel && !$large) {
                continue;
            }

            // A truck stop is just fuel to a car, unless it is a known chain: each of those is
            // worth a line. To a large vehicle every truck stop is, but OSM often maps one stop
            // as several objects (the shop, the truck lanes).
            $thinAs = $category === Place::TRUCK_STOP ? ($large || $chain !== null ? Place::TRUCK_STOP : Place::FUEL) : $category;

            if (isset(self::THIN_M[$thinAs])) {
                $bin = $thinAs . ':' . (int) floor(($hit['along_m'] - $fromM) / self::THIN_M[$thinAs]);

                if (isset($bins[$bin])) {
                    continue;
                }

                $bins[$bin] = true;
            }

            $items[] = $this->placeItem($hit, $category, $chain, $large, $units);
        }

        // Several objects for one stop. Within half a mile of a listed truck stop: a plain fuel
        // station is its car side (to a large vehicle, or when it is the same brand), another
        // piece of the same chain is the same stop, an unnamed truck stop is its truck lanes,
        // and services or a rest area with the stop's own name is the stop again. The truck
        // stop's line says more.
        $truckStops = array_values(array_filter($items, static fn (array $item): bool => $item['kind'] === Place::TRUCK_STOP));
        $items = array_values(array_filter($items, static function (array $item) use ($truckStops, $large): bool {
            foreach ($truckStops as $stop) {
                if ($stop['id'] === $item['id'] || abs($item['along_m'] - $stop['along_m']) > self::BESIDE_M) {
                    continue;
                }

                $sameBrand = $item['brand'] !== null && $item['brand'] === $stop['brand'];

                if ($item['kind'] === Place::FUEL && ($large || $sameBrand)) {
                    return false;
                }

                if ($item['kind'] === Place::TRUCK_STOP && $sameBrand && $stop['along_m'] < $item['along_m']) {
                    return false;
                }

                if ($item['kind'] === Place::TRUCK_STOP && $item['brand'] === null && $item['named'] === false && $stop['brand'] !== null) {
                    return false;
                }

                if ($item['kind'] === Place::REST_AREA && ($stop['brand'] !== null && stripos($item['title'], $stop['brand']) !== false || $item['title'] === $stop['title'])) {
                    return false;
                }
            }

            return true;
        }));

        foreach ($items as &$item) {
            unset($item['named']);
        }
        unset($item);

        $items = $this->withExits($items, $line, $fromM, $toM);

        foreach (CorridorService::fuelGaps($fuel, $fromM, $toM, $searchedTo, $line->total) as $gap) {
            $items[] = $this->fuelGapItem($gap, $line, $units);
        }

        return $items;
    }

    /**
     * Truck stops and fuel off a motorway get the exit they are at: the numbered junction
     * (OSM highway=motorway_junction) on the route just before them, or just after. A stop on
     * the route itself (a service plaza, a stop on an ordinary road) has none.
     *
     * @param list<array> $items
     * @return list<array>
     */
    private function withExits(array $items, RouteLine $line, float $fromM, float $toM): array
    {
        $wants = static fn (array $item): bool => in_array($item['kind'], [Place::TRUCK_STOP, Place::FUEL], true) && $item['offset_m'] >= self::EXIT_MIN_OFFSET_M;

        if (array_filter($items, $wants) === []) {
            return $items;
        }

        $junctions = $this->corridor->places($line, max(0.0, $fromM - self::EXIT_BEFORE_M), min($line->total, $toM + self::EXIT_AFTER_M), [Place::JUNCTION]);

        foreach ($items as &$item) {
            if (!$wants($item)) {
                continue;
            }

            $best = null;

            foreach ($junctions as $junction) {
                $gap = $item['along_m'] - $junction['along_m'];

                // Before the stop (the exit you take for it) up to EXIT_BEFORE_M; after it only
                // a little (a stop just ahead of its own ramp). Before counts double as near.
                if ($gap > self::EXIT_BEFORE_M || -$gap > self::EXIT_AFTER_M) {
                    continue;
                }

                $score = $gap >= 0 ? $gap : -$gap * 2;
                $number = PlaceImporter::exitNumber($junction['place']['tags']);

                if ($number !== null && ($best === null || $score < $best[0])) {
                    $best = [$score, $number];
                }
            }

            if ($best !== null) {
                $item['exit'] = $best[1];
                $item['label'] .= ' · Exit ' . $best[1];
                $item['detail'] = 'Exit ' . $best[1] . ' · ' . $item['detail'];
            }
        }
        unset($item);

        return $items;
    }

    /**
     * Overnight stops with confirmed RV hookups (rv_hookups yes) within OvernightSearch's
     * OFF_ROUTE_M of the route, as items of kind overnight. Where a stop is a place already in
     * the list (same OSM object), it takes that item's place and exit.
     *
     * @param list<array> $items
     * @return list<array>
     */
    private function withOvernight(array $items, RouteLine $line, float $fromM, float $toM): array
    {
        $search = new OvernightSearch($this->corridor, $this->overnight);

        foreach ($search->stopHits($line, $fromM, $toM) as $hit) {
            $stop = $hit['stop'];

            if ($stop['rv_hookups'] !== OvernightStop::YES) {
                continue;
            }

            $short = OvernightSearch::shortName($stop);
            $details = ['RV hookups confirmed'];
            if ($stop['hookup_types'] !== []) {
                $details[] = implode(', ', $stop['hookup_types']);
            }
            $details[] = $hit['offset_m'] >= 0.1 * RouteLine::METRES_PER_MILE ? round($hit['offset_m'] / RouteLine::METRES_PER_MILE, 1) . ' mi off route' : 'On route';
            if ($stop['reservable'] === OvernightStop::YES) {
                $details[] = 'Reservable';
            }

            $item = $this->item('overnight', '🔌', OvernightStop::displayName($stop), implode(' · ', $details), 'info', 'Waypoint', $hit['along_m'], $stop['lat'], $stop['lng'], 'overnight:' . $stop['id'], $short . ' with RV hookups');
            $item['label'] = $short . ' · RV hookups';
            $item['brand'] = $short;
            $item['offset_m'] = round($hit['offset_m'], 1);
            $item['ref'] = 'stop:' . $stop['id'];

            // The same place as a truck stop (or fuel, or campground) item: one line, with its exit.
            if ($stop['osm_ref'] !== null) {
                foreach ($items as $index => $other) {
                    if ($other['id'] === 'osm:' . $stop['osm_ref']) {
                        if (isset($other['exit'])) {
                            $item['exit'] = $other['exit'];
                            $item['label'] .= ' · Exit ' . $other['exit'];
                            $item['detail'] = 'Exit ' . $other['exit'] . ' · ' . $item['detail'];
                        }

                        unset($items[$index]);
                    }
                }
            }

            $items[] = $item;
        }

        return array_values($items);
    }

    /**
     * OpenStreetMap's roads under construction that lie along the route: a road being built
     * beside it (new lanes, a new carriageway) or the route's own road tagged as under
     * construction. Each is placed where the route first meets it; overlapping ones are one
     * item. OSM is often behind the real world, so they are only ever "reported construction
     * (may be outdated)", never presented as current.
     *
     * @return list<array>
     */
    private function constructionItems(RouteLine $line, float $fromM, float $toM, string $units): array
    {
        $stretches = [];

        foreach ($this->corridor->places($line, $fromM, $toM, [Place::CONSTRUCTION]) as $hit) {
            $place = $hit['place'];
            $points = is_array($place['tags']['_line'] ?? null) ? $place['tags']['_line'] : [[$place['lat'], $place['lng']]];
            // The route itself is under construction (an open road tagged so), or a new road is
            // being built: that one must run beside the route, not just cross it.
            $onRoad = ($place['tags']['highway'] ?? null) !== 'construction';
            $near = $onRoad ? self::CONSTRUCTION_ON_ROAD_M : self::CONSTRUCTION_BESIDE_M;
            $searchFrom = max($fromM, $hit['along_m'] - CorridorService::BUFFERS_M[Place::CONSTRUCTION] * 2);
            $searchTo = min($toM, $hit['along_m'] + CorridorService::BUFFERS_M[Place::CONSTRUCTION] * 2);
            $alongs = [];

            foreach ($points as $point) {
                if (!is_array($point) || count($point) !== 2) {
                    continue;
                }

                $projected = $line->project((float) $point[0], (float) $point[1], $searchFrom, $searchTo, $near);

                if ($projected['offset_m'] <= $near) {
                    $alongs[] = $projected['along_m'];
                }
            }

            if ($alongs === [] || (!$onRoad && (count($alongs) < 2 || max($alongs) - min($alongs) < self::CONSTRUCTION_MIN_M))) {
                continue;
            }

            $stretches[] = ['from' => min($alongs), 'to' => max($alongs), 'place' => $place];
        }

        usort($stretches, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
        $merged = [];

        foreach ($stretches as $stretch) {
            $last = array_key_last($merged);

            if ($last !== null && $stretch['from'] <= $merged[$last]['to'] + self::CONSTRUCTION_MERGE_M) {
                $merged[$last]['to'] = max($merged[$last]['to'], $stretch['to']);
                $merged[$last]['places'][] = $stretch['place'];
                continue;
            }

            $merged[] = ['from' => $stretch['from'], 'to' => $stretch['to'], 'places' => [$stretch['place']]];
        }

        return array_map(function (array $stretch) use ($line, $units): array {
            $first = $stretch['places'][0];
            $length = $stretch['to'] - $stretch['from'];
            $names = array_values(array_unique(array_filter(array_map(static fn (array $place): ?string => $place['name'], $stretch['places']))));
            [$lat, $lng] = $line->pointAt($stretch['from']);
            $detail = implode(' · ', array_filter([
                $names !== [] ? $names[0] : null,
                $length >= 0.3 * RouteLine::METRES_PER_MILE ? 'About ' . Units::formatDistance($length, $units) . ' along the route' : null,
                'From OpenStreetMap: may be outdated',
            ]));

            $item = $this->item('osm_construction', '🚧', 'Reported construction', $detail, 'notice', 'OpenStreetMap', $stretch['from'], $lat, $lng, 'osm:' . $first['osm_type'] . ':' . $first['osm_id'], 'Reported construction');
            $item['label'] = 'Reported construction';
            $item['length_m'] = round($length, 1);

            return $item;
        }, $merged);
    }

    /**
     * @param ?array{label: string, spoken: string, truck: bool} $chain
     */
    private function placeItem(array $hit, string $category, ?array $chain, bool $large, string $units): array
    {
        $place = $hit['place'];
        $tags = $place['tags'];
        $title = $place['name'] ?? $place['brand'] ?? self::PLACE_LABELS[$category];
        $details = [];

        if ($place['name'] !== null && $place['brand'] !== null && stripos($place['name'], $place['brand']) === false) {
            $details[] = $place['brand'];
        }

        $details[] = $title === self::PLACE_LABELS[$category] ? null : self::PLACE_LABELS[$category];
        $details[] = $hit['offset_m'] >= 0.1 * RouteLine::METRES_PER_MILE ? Units::formatDistance($hit['offset_m'], $units) . ' off route' : 'On route';

        if ($large && in_array($category, [Place::FUEL, Place::TRUCK_STOP], true)) {
            $details[] = $place['category'] === Place::TRUCK_STOP || ($chain['truck'] ?? false) || in_array($tags['hgv'] ?? null, ['yes', 'designated'], true)
                ? 'Large-vehicle access likely'
                : 'Large-vehicle access unverified';
        }

        if ($category === Place::CAMPGROUND) {
            if ($large) {
                $details[] = in_array($tags['motorhome'] ?? null, ['yes', 'designated'], true) || ($tags['caravans'] ?? null) === 'yes'
                    ? 'RV sites likely'
                    : 'RV access unverified';
            }

            if (in_array($tags['sanitary_dump_station'] ?? null, ['yes', 'customers'], true)) {
                $details[] = 'Dump station listed';
            }
        }

        // What the voice says before "in 10 miles": spoken for the kinds a driver can choose to hear.
        $spoken = match ($category) {
            Place::TRUCK_STOP => $chain['spoken'] ?? ($place['name'] ?? 'A truck stop'),
            Place::REST_AREA => ($tags['highway'] ?? null) === 'services' && $place['name'] !== null ? $place['name'] : 'Rest area',
            Place::CAMPGROUND => $place['name'] !== null ? 'Campground, ' . $place['name'] : 'A campground',
            default => null,
        };

        $item = $this->item(
            $category,
            self::PLACE_ICONS[$category],
            $title,
            implode(' · ', array_filter($details)),
            'info',
            'OpenStreetMap',
            $hit['along_m'],
            (float) $place['lat'],
            (float) $place['lng'],
            'osm:' . $place['osm_type'] . ':' . $place['osm_id'],
            $spoken,
        );
        // The Up Next strip's one to three words: the chain, the brand, a short name, or what it is.
        $shortName = $place['name'] !== null && mb_strlen($place['name']) <= self::LABEL_NAME_MAX ? $place['name'] : null;
        $item['label'] = $chain['label'] ?? match ($category) {
            Place::FUEL => $place['brand'] ?? 'Fuel',
            Place::TRUCK_STOP => $place['brand'] ?? $shortName ?? 'Truck stop',
            Place::REST_AREA => ($tags['highway'] ?? null) === 'services' ? ($shortName ?? 'Services') : 'Rest area',
            default => self::PLACE_LABELS[$category],
        };
        $item['brand'] = $chain['label'] ?? $place['brand'];
        $item['named'] = $place['name'] !== null;
        $item['offset_m'] = round($hit['offset_m'], 1);

        return $item;
    }

    /**
     * Rest areas serving the direction of travel from $fromM to $toM, and the first one past
     * $toM (so the next is always known), with the gaps of 100 miles or more that reach into
     * the window. $analysis is the drive's whole-route one; without it (a plan) the stretch is
     * worked out here, when a rest area service was given.
     */
    private function restAreaItems(?array $analysis, RouteLine $line, array $route, float $fromM, float $toM, string $units): array
    {
        if ($analysis === null) {
            if ($this->restAreas === null) {
                return [];
            }

            $analysis = $this->restAreas->analyse($line, $route, $fromM, min($line->total, $toM + RestAreaService::GAP_M));
        }

        $items = [];
        $beyond = false;

        foreach ($analysis['rest_areas'] as $entry) {
            if ($entry['along_m'] < $fromM) {
                continue;
            }

            if ($entry['along_m'] > $toM) {
                if ($beyond) {
                    break;
                }

                $beyond = true;
            }

            $items[] = $this->restAreaItem($entry, $line, $units);
        }

        foreach ($analysis['gaps'] as $gap) {
            $start = max($gap['from_m'], $fromM);

            // A gap is listed from where it starts, or from here when the car is in it and
            // there is still a long way to go.
            if ($gap['to_m'] - $start < RestAreaService::GAP_M / 4 || $start > $toM) {
                continue;
            }

            $items[] = $this->restGapItem($gap, $start, $line, $units);
        }

        return $items;
    }

    private const REST_AREA_WORDS = [
        RestAreaService::KIND_REST_AREA => ['rest area', 'Rest area'],
        RestAreaService::KIND_WELCOME => ['welcome center', 'Welcome center'],
        RestAreaService::KIND_SERVICES => ['service plaza', 'Services'],
    ];

    private function restAreaItem(array $entry, RouteLine $line, string $units): array
    {
        [$what, $short] = self::REST_AREA_WORDS[$entry['kind']] ?? self::REST_AREA_WORDS[RestAreaService::KIND_REST_AREA];
        $bound = ucfirst($entry['direction']) . 'bound';
        $named = $entry['kind'] !== RestAreaService::KIND_REST_AREA && $entry['name'] !== null;
        $title = $named ? $entry['name'] : "{$bound} {$what}";
        $details = [];

        if ($named) {
            $details[] = "{$bound} {$what}";
        } elseif ($entry['name'] !== null) {
            $details[] = $entry['name'];
        }

        if ($entry['amenities'] !== []) {
            $details[] = implode(', ', $entry['amenities']);
        }

        $next = $entry['next_m'];
        $rest = $line->total - $entry['along_m'];
        $details[] = $next !== null
            ? "Next {$entry['direction']}bound {$what}: " . Units::formatDistance($next, $units) . ' after this'
            : ($rest >= 20 * RouteLine::METRES_PER_MILE ? "The last {$entry['direction']}bound one on this route" : null);

        $spokenAfter = match (true) {
            $next !== null && $next >= RestAreaService::GAP_M => "It's the last one for " . self::spokenDistance($next, $units) . '.',
            $next !== null => 'The next one is ' . self::spokenDistance($next, $units) . ' after that.',
            $rest >= RestAreaService::GAP_M => "It's the last one on your route for " . self::spokenDistance($rest, $units) . '.',
            default => null,
        };

        $shortName = $named && mb_strlen($entry['name']) <= self::LABEL_NAME_MAX && $entry['kind'] === RestAreaService::KIND_SERVICES ? $entry['name'] : $short;
        $item = $this->item(Place::REST_AREA, '🅿️', $title, implode(' · ', array_filter($details)), 'info', 'OpenStreetMap', $entry['along_m'], $entry['lat'], $entry['lng'], 'rest_area:' . $entry['osm_ref'], "{$bound} {$what}");
        $item['label'] = $next !== null ? $shortName . ' · next ' . Units::formatDistance($next, $units) : $shortName;
        $item['direction'] = $entry['direction'];
        $item['next_m'] = $next;
        $item['spoken_after'] = $spokenAfter;
        $item['amenities'] = $entry['amenities'];
        $item['offset_m'] = $entry['offset_m'];

        return $item;
    }

    private function restGapItem(array $gap, float $startM, RouteLine $line, string $units): array
    {
        $length = $gap['to_m'] - $startM;
        [$lat, $lng] = $line->pointAt($startM);
        $title = 'No rest area for ' . Units::formatDistance($length, $units);
        $detail = $gap['to_destination']
            ? 'No rest area found for your direction of travel before your destination.'
            : 'No rest area found for your direction of travel along this stretch.';
        $item = $this->item('rest_gap', '🅿️', $title, $detail, 'notice', 'OpenStreetMap', $startM, $lat, $lng, 'rest_gap:' . ($gap['after'] ?? 'start'));
        $item['label'] = 'Rest area gap';
        $item['gap_m'] = round($length, 1);

        return $item;
    }

    private function fuelGapItem(array $gap, RouteLine $line, string $units): array
    {
        $length = Units::formatDistance($gap['length_m'], $units);
        $spokenLength = self::spokenDistance($gap['length_m'], $units);
        $stop = $gap['last_stop'];
        [$lat, $lng] = $stop !== null ? [(float) $stop['place']['lat'], (float) $stop['place']['lng']] : $line->pointAt($gap['from_m']);
        $more = $gap['open'] ? '+' : '';

        if ($stop === null) {
            $title = "No fuel for {$length}{$more}";
            $spoken = "No fuel for the next {$spokenLength}";
        } else {
            $title = "Last fuel for {$length}{$more}";
            $spoken = "Last fuel for {$spokenLength}";
        }

        $detail = match (true) {
            $gap['to_destination'] => 'No fuel stop within half a mile of the route before your destination.',
            $gap['open'] => 'No fuel stop within half a mile of the route for at least this far.',
            default => 'No fuel stop within half a mile of the route until then.',
        };

        if ($stop !== null) {
            $name = $stop['place']['name'] ?? $stop['place']['brand'] ?? null;
            $detail = ($name !== null ? "{$name} is the last stop. " : '') . $detail;
        }

        $item = $this->item('fuel_gap', '⛽', $title, $detail, 'notice', 'OpenStreetMap', $gap['from_m'], $lat, $lng, 'fuel_gap:' . ($stop !== null ? $stop['place']['osm_type'] . ':' . $stop['place']['osm_id'] : 'start'), $spoken);
        $item['gap_m'] = round($gap['length_m'], 1);
        $item['label'] = ($stop === null ? 'No fuel · ' : 'Last fuel · ') . $length . $more;

        return $item;
    }

    private function weatherItem(WeatherEvent $event, RouteLine $line, float $fromM, float $toM): ?array
    {
        $along = $event->alongM;

        if ($along === null) {
            $hit = $line->project($event->lat, $event->lng, $fromM, $toM);

            if ($hit['offset_m'] > 2000) {
                return null;
            }

            $along = $hit['along_m'];
        }

        if ($along < $fromM || $along > $toM) {
            return null;
        }

        $icon = match ($event->type) {
            'visibility' => '🌫️',
            'wind' => '💨',
            'alert' => '⚠️',
            default => match (true) {
                (bool) preg_match('/thunder/i', $event->title) => '⛈️',
                (bool) preg_match('/snow|flurr|blizzard/i', $event->title) => '🌨️',
                (bool) preg_match('/ice|freezing|sleet/i', $event->title) => '🧊',
                default => '🌧️',
            },
        };

        return $this->item(
            $event->type === 'precipitation' ? 'weather' : 'weather_' . $event->type,
            $icon,
            $event->title,
            $event->detail,
            $event->severity,
            $event->source,
            $along,
            $event->lat,
            $event->lng,
            $event->id,
            $event->spoken,
        );
    }

    /**
     * The incidents on the route as items. Those of one type on one road whose stretches of
     * route lie within TRAFFIC_MERGE_M of each other are one item (both directions of a closure,
     * or its segments): placed where the route first reaches any of them, with the largest delay
     * any of them gives. Incidents with no road named are never merged.
     *
     * @param list<TrafficIncident> $incidents
     * @return list<array>
     */
    private function incidentItems(array $incidents, RouteLine $line, float $fromM, float $toM): array
    {
        $hits = [];

        foreach ($incidents as $incident) {
            $hit = null;

            foreach ($incident->points as [$lat, $lng]) {
                $projected = $line->project($lat, $lng, $fromM, $toM);

                if ($projected['offset_m'] > self::TRAFFIC_NEAR_M) {
                    continue;
                }

                if ($hit === null || $projected['along_m'] < $hit['start']) {
                    $hit = ['start' => $projected['along_m'], 'end' => max($hit['end'] ?? 0.0, $projected['along_m']), 'lat' => $lat, 'lng' => $lng, 'incident' => $incident];
                } else {
                    $hit['end'] = max($hit['end'], $projected['along_m']);
                }
            }

            if ($hit !== null) {
                // Cross streets in the order the route meets them: a listing that runs the other
                // way ("900 W to Redwood Rd" on an eastbound route) is read backwards.
                $hit['cross_streets'] = $incident->crossStreets;

                if (count($incident->points) > 1) {
                    [$startLat, $startLng] = $incident->points[0];
                    [$endLat, $endLng] = $incident->points[count($incident->points) - 1];

                    if ($line->project($startLat, $startLng, $fromM, $toM)['along_m'] > $line->project($endLat, $endLng, $fromM, $toM)['along_m']) {
                        $hit['cross_streets'] = array_reverse($incident->crossStreets);
                    }
                }

                $hits[] = $hit;
            }
        }

        usort($hits, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $groups = [];
        $open = [];

        foreach ($hits as $hit) {
            $incident = $hit['incident'];
            $key = $incident->road !== null ? $incident->category . '|' . mb_strtolower($incident->road) : null;

            if ($key !== null && isset($open[$key]) && $hit['start'] <= $groups[$open[$key]]['end'] + self::TRAFFIC_MERGE_M) {
                $groups[$open[$key]]['members'][] = $hit;
                $groups[$open[$key]]['end'] = max($groups[$open[$key]]['end'], $hit['end']);
                continue;
            }

            $groups[] = ['members' => [$hit], 'end' => $hit['end']];

            if ($key !== null) {
                $open[$key] = array_key_last($groups);
            }
        }

        return array_map(fn (array $group): array => $this->incidentItem($group['members']), $groups);
    }

    /** @param non-empty-list<array{start: float, end: float, lat: float, lng: float, incident: TrafficIncident, cross_streets: list<string>}> $members earliest first */
    private function incidentItem(array $members): array
    {
        $first = $members[0];
        $incident = $first['incident'];
        [$icon, $type, $severity, $spoken] = self::INCIDENTS[$incident->category];
        $delays = array_filter(array_map(static fn (array $member): ?int => $member['incident']->delayS, $members), 'is_int');
        $delay = $delays !== [] ? max($delays) : null;
        $crossStreets = array_values(array_unique(array_merge(...array_map(static fn (array $member): array => $member['cross_streets'], $members))));

        $details = array_filter([
            // "Closed" under "Road closed" says nothing new.
            $incident->description !== '' && stripos($type, $incident->description) === false ? $incident->description : null,
            match (count($crossStreets)) {
                0 => null,
                1 => 'At ' . $crossStreets[0],
                default => 'Between ' . implode(', ', array_slice($crossStreets, 0, -1)) . ' and ' . end($crossStreets),
            },
            $delay !== null ? 'Delay about ' . Units::formatDuration($delay) : null,
        ]);

        // The road it is on is the main line: "Road closed · W 200 S".
        $title = $incident->road !== null ? "{$type} · {$incident->road}" : $type;
        $item = $this->item($incident->category, $icon, $title, implode(' · ', $details), $severity, $incident->source, $first['start'], $first['lat'], $first['lng'], $incident->id, $spoken);
        $item['road'] = $incident->road;
        $item['delay_s'] = $delay;
        $item['incident_count'] = count($members);
        $item['label'] = $type;

        return $item;
    }

    private function item(string $kind, string $icon, string $title, string $detail, string $severity, string $source, float $alongM, float $lat, float $lng, string $id, ?string $spoken = null): array
    {
        return [
            'id' => $id,
            'kind' => $kind,
            'icon' => $icon,
            'title' => $title,
            'detail' => $detail,
            'distance_ahead_m' => 0.0,
            'along_m' => $alongM,
            'eta' => null,
            'lat' => round($lat, 6),
            'lng' => round($lng, 6),
            'severity' => $severity,
            'source' => $source,
            'spoken' => $spoken,
        ];
    }

    /** "74 miles", "12 kilometres": a length as the voice says it, whole units from 10 up. */
    public static function spokenDistance(float $metres, string $units): string
    {
        if ($units === Units::METRIC) {
            $km = $metres / 1000;
            $value = $km < 10 ? round($km, 1) : round($km);

            return ($value == 1 ? '1 kilometre' : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . ' kilometres');
        }

        $miles = $metres / RouteLine::METRES_PER_MILE;
        $value = $miles < 10 ? round($miles, 1) : round($miles);

        return ($value == 1 ? '1 mile' : rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . ' miles');
    }
}
