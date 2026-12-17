<?php

namespace Keel\App\Services\Overnight;

/** Where overnight stops come from: the overnight_stops table, or a stand-in in tests. */
interface OvernightSource
{
    /**
     * Current (not retired) stops inside a box.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $box [minLng, minLat, maxLng, maxLat]
     * @return list<array> overnight_stops rows, hookup_types as a list
     */
    public function inBox(array $box): array;
}
