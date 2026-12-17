<?php

namespace Keel\App\Services\LookAhead;

/**
 * Truck stop and travel center chains, recognised from a place's OpenStreetMap brand (or its
 * name, when the brand is missing), so Look Ahead can show "Love's" rather than "Fuel station"
 * and treat the stop as a truck stop even where OSM has no hgv tag on it.
 *
 * truck: the chain is built for trucks (large-vehicle access "likely"). Buc-ee's is a travel
 * center that bans tractor-trailers, so it is listed, but not as a truck stop.
 */
class TravelCenters
{
    /** [pattern on brand or name, short label, spoken name, built for trucks] */
    private const CHAINS = [
        ['/^love\'?s\b/i', 'Love\'s', 'Love\'s Travel Stop', true],
        ['/^pilot\b(?!.*flying)/i', 'Pilot', 'Pilot Travel Center', true],
        ['/^(pilot\s+)?flying\s*j\b/i', 'Flying J', 'Flying J Travel Center', true],
        ['/^(ta\b|ta\s+express|travel\s*centers?\s+of\s+america)/i', 'TA', 'TA Travel Center', true],
        ['/^petro\b(?!\s*(canada|-canada))/i', 'Petro', 'Petro Stopping Center', true],
        ['/^buc-?ee\'?s\b/i', 'Buc-ee\'s', 'Buc-ee\'s', false],
        ['/^sapp\s+bros/i', 'Sapp Bros', 'Sapp Bros Travel Center', true],
        ['/^ambest\b/i', 'AMBEST', 'AMBEST Travel Center', true],
        ['/^road\s*ranger\b/i', 'Road Ranger', 'Road Ranger', true],
        ['/^bosselman\b/i', 'Bosselman', 'Bosselman Travel Center', true],
        ['/^little\s+america\b/i', 'Little America', 'Little America', true],
        ['/^iowa\s*80\b/i', 'Iowa 80', 'Iowa 80 Truckstop', true],
        ['/^kenly\s*95\b/i', 'Kenly 95', 'Kenly 95 Petro', true],
        ['/^town\s+pump\b/i', 'Town Pump', 'Town Pump', true],
    ];

    /** Names that say "travel center" or "truck stop" outright, for an unbranded stop. */
    private const GENERIC = '/\b(truck\s*stop|travel\s*(center|centre|plaza|stop)|truck\s*plaza)\b/i';

    /**
     * The chain a place belongs to, from its brand first, then its name:
     * {label, spoken, truck} or null.
     *
     * @param array{brand?: ?string, name?: ?string, tags?: array} $place
     * @return array{label: string, spoken: string, truck: bool}|null
     */
    public static function chain(array $place): ?array
    {
        foreach ([$place['brand'] ?? null, $place['tags']['operator'] ?? null, $place['name'] ?? null] as $text) {
            $text = trim(str_replace(["\u{2019}", '`'], "'", (string) $text));

            if ($text === '') {
                continue;
            }

            foreach (self::CHAINS as [$pattern, $label, $spoken, $truck]) {
                if (preg_match($pattern, $text) === 1) {
                    return ['label' => $label, 'spoken' => $spoken, 'truck' => $truck];
                }
            }
        }

        return null;
    }

    /** True for a fuel station whose name calls it a travel center or truck stop. */
    public static function namedAsTruckStop(array $place): bool
    {
        return preg_match(self::GENERIC, (string) ($place['name'] ?? '')) === 1;
    }
}
