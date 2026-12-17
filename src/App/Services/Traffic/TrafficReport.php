<?php

namespace Keel\App\Services\Traffic;

/**
 * Incidents a provider found in some boxes. enabled false: no provider is set up (no key),
 * which is not an error and shows nothing. available false: it is set up but some boxes could
 * not be fetched.
 */
readonly class TrafficReport
{
    /** @param list<TrafficIncident> $incidents */
    public function __construct(
        public bool $enabled,
        public bool $available,
        public array $incidents = [],
        public ?string $attribution = null,
    ) {
    }

    public static function disabled(): self
    {
        return new self(false, true);
    }
}
