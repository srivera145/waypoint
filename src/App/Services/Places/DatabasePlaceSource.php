<?php

namespace Keel\App\Services\Places;

use Keel\App\Models\Place;

/** Candidate places from the places table, through its spatial index. */
class DatabasePlaceSource implements PlaceSource
{
    public function inBox(array $box, array $categories): array
    {
        return Place::inBox($box, $categories);
    }
}
