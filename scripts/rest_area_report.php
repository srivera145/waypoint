<?php

declare(strict_types=1);

/**
 * Plans a route and lists every rest area near it: those shown (they serve the direction of
 * travel) and those left out, with why, plus the gaps and the "next one" distances. For checking
 * RestAreaDirections against real roads (docs/rest-areas.md).
 *
 *   php scripts/rest_area_report.php --from=32.3199,-106.7637 --to=31.7619,-106.4850 [--fresh] [--json]
 *
 * --fresh ignores and doesn't write the stored checks (rest_area_checks): every rest area is
 * asked of the routing engine again. Needs the routing engine (Valhalla) running.
 */

use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\App\Services\RestAreas\RestAreaDirections;
use Keel\App\Services\RestAreas\RestAreaService;
use Keel\App\Services\Routing\RouteRequest;
use Keel\App\Services\Routing\RoutingProviders;
use Keel\Core\Env;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

Env::load(dirname(__DIR__));
$options = getopt('', ['from:', 'to:', 'fresh', 'json']);
$point = static function (?string $value): ?array {
    if ($value === null || !preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/', $value, $m)) {
        return null;
    }

    return [(float) $m[1], (float) $m[2]];
};
$from = $point($options['from'] ?? null);
$to = $point($options['to'] ?? null);

if ($from === null || $to === null) {
    fwrite(STDERR, "usage: php scripts/rest_area_report.php --from=lat,lng --to=lat,lng [--fresh] [--json]\n");
    exit(2);
}

$provider = RoutingProviders::resolve();
$route = $provider->route(new RouteRequest($from[0], $from[1], $to[0], $to[1], 'car', alternates: 0))[0]->toArray();
$line = RouteLine::fromRoute($route);
$service = new RestAreaService(new CorridorService(), new RestAreaDirections($provider, !isset($options['fresh'])), '');
$analysis = $service->analyse($line, $route);

if (isset($options['json'])) {
    echo json_encode(['route_m' => round($line->total, 1)] + $analysis, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

$mi = static fn (?float $m): string => $m === null ? '-' : sprintf('%.1f mi', $m / RouteLine::METRES_PER_MILE);
printf("Route %s → %s: %s\n\n", implode(',', $from), implode(',', $to), $mi($line->total));
printf("SHOWN (serve this direction): %d\n", count($analysis['rest_areas']));

foreach ($analysis['rest_areas'] as $entry) {
    printf("  %-8s %-46s %-9s %s; next %s\n", $mi($entry['along_m']), mb_substr($entry['name'] ?? '(unnamed ' . str_replace('_', ' ', $entry['kind']) . ')', 0, 46), $entry['direction'] . 'bound', $entry['reason'], $mi($entry['next_m']));

    if ($entry['amenities'] !== []) {
        printf("  %-8s   %s\n", '', implode(', ', $entry['amenities']));
    }
}

printf("\nLEFT OUT: %d (OSM objects checked: %d other direction, %d direction unknown)\n", count($analysis['excluded']), $analysis['counts']['other_way'], $analysis['counts']['unknown']);

foreach ($analysis['excluded'] as $entry) {
    printf("  %-8s %-46s %-9s %s\n", $mi($entry['along_m']), mb_substr($entry['name'] ?? '(unnamed)', 0, 46), $entry['result'], $entry['reason']);
}

printf("\nGAPS of 100+ miles: %d\n", count($analysis['gaps']));

foreach ($analysis['gaps'] as $gap) {
    printf("  %s to %s (%s)%s\n", $mi($gap['from_m']), $mi($gap['to_m']), $mi($gap['length_m']), $gap['to_destination'] ? ', to the destination' : '');
}
