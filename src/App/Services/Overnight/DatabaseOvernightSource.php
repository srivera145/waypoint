<?php

namespace Keel\App\Services\Overnight;

use Keel\App\Models\OvernightStop;

class DatabaseOvernightSource implements OvernightSource
{
    public function inBox(array $box): array
    {
        return OvernightStop::inBox($box);
    }
}
