<?php

declare(strict_types=1);

namespace Tests\Support;

use Keel\App\Services\LookAhead\CorridorService;
use Keel\App\Services\Places\PlaceSource;
use Keel\App\Services\RestAreas\RestAreaDirections;
use Keel\App\Services\RestAreas\RestAreaService;

/**
 * Rest area services for tests, over a FakeRoutingProvider: no Valhalla, no stored checks, no log.
 */
final class RestAreaFakes
{
    /** Every rest area serves the route's direction: a path straight in and on, no detour. */
    public static function servingAll(?PlaceSource $places = null): RestAreaService
    {
        return self::answering(static fn (array $request): array => self::straight($request), $places);
    }

    /**
     * @param \Closure(array $request): ?array $answer what the routing engine answers per request
     */
    public static function answering(\Closure $answer, ?PlaceSource $places = null, ?FakeRoutingProvider $routing = null): RestAreaService
    {
        $routing ??= new FakeRoutingProvider();
        $routing->accessAnswer = $answer;

        return new RestAreaService(new CorridorService($places), new RestAreaDirections($routing, false), '');
    }

    /** from → via → to, its length the straight lines between them. */
    public static function straight(array $request): array
    {
        $points = [
            [$request['from']['lat'], $request['from']['lng']],
            [$request['via']['lat'], $request['via']['lng']],
            [$request['to']['lat'], $request['to']['lng']],
        ];

        return ['length_m' => self::length($points), 'points' => $points];
    }

    /**
     * The wrong side: on past the rest area to an exit $beyondM further, back along the other
     * carriageway to the rest area, and on to `to` the same way.
     */
    public static function turningAround(array $request, float $beyondM = 3000.0): array
    {
        $from = [$request['from']['lat'], $request['from']['lng']];
        $via = [$request['via']['lat'], $request['via']['lng']];
        $to = [$request['to']['lat'], $request['to']['lng']];
        // Further along the line from `from` through `via`.
        $scale = $beyondM / max(1.0, \Keel\App\Services\LookAhead\RouteLine::distance($from, $via));
        $exit = [$via[0] + ($via[0] - $from[0]) * $scale, $via[1] + ($via[1] - $from[1]) * $scale];
        $points = [$from, $via, $exit, $via, $exit, $to];

        return ['length_m' => self::length($points), 'points' => $points];
    }

    private static function length(array $points): float
    {
        $total = 0.0;

        for ($i = 1, $n = count($points); $i < $n; $i++) {
            $total += \Keel\App\Services\LookAhead\RouteLine::distance($points[$i - 1], $points[$i]);
        }

        return $total;
    }
}
