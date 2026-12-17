<?php

namespace Keel\App\Services\Overnight;

use Keel\App\Models\OvernightStop;

/**
 * Checks one overnight stop as an admin typed it or a CSV row gives it, and returns the values
 * to store. Every message says what to fix, so a CSV report can list them by line.
 *
 * Fields (all strings, as a form or CSV gives them): name, brand, lat, lng, rv_hookups (yes, no,
 * unknown; blank is unknown), hookup_types (30A, 50A, water, sewer: an array, or one string
 * split on ; , | or spaces), sites, reservable (yes, no, unknown), reservation_url, source,
 * notes, and last_verified (YYYY-MM-DD, CSV only).
 *
 * Hookup types are only accepted with rv_hookups yes: types on an unconfirmed stop would read
 * as confirmed.
 */
class OvernightStopValidator
{
    public const NAME_MAX = 200;
    public const BRAND_MAX = 80;
    public const SOURCE_MAX = 120;
    public const NOTES_MAX = 500;
    public const URL_MAX = 500;
    public const SITES_MAX = 2000;

    /**
     * @return array{0: array, 1: array<string, string>} the values to store, and errors by field
     */
    public static function validate(array $input): array
    {
        $text = static fn (string $key): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($input[$key] ?? '')));
        $errors = [];
        $values = [];

        $values['name'] = $text('name');
        if ($values['name'] === '' || mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = 'Give the stop a name, at most ' . self::NAME_MAX . ' characters.';
        }

        $brand = $text('brand');
        $values['brand'] = $brand === '' ? null : $brand;
        if (mb_strlen($brand) > self::BRAND_MAX) {
            $errors['brand'] = 'Keep the brand to ' . self::BRAND_MAX . ' characters.';
        }

        $lat = $text('lat');
        $lng = $text('lng');
        if (!is_numeric($lat) || abs((float) $lat) > 90) {
            $errors['lat'] = 'Give the latitude in decimal degrees, -90 to 90 (e.g. 30.0838).';
        } else {
            $values['lat'] = round((float) $lat, 7);
        }
        if (!is_numeric($lng) || abs((float) $lng) > 180) {
            $errors['lng'] = 'Give the longitude in decimal degrees, -180 to 180 (e.g. -94.1265).';
        } else {
            $values['lng'] = round((float) $lng, 7);
        }

        $values['rv_hookups'] = self::status($text('rv_hookups'), 'rv_hookups', 'RV hookups', $errors);
        $values['reservable'] = self::status($text('reservable'), 'reservable', 'Reservable', $errors);

        $types = $input['hookup_types'] ?? [];
        $types = is_array($types) ? $types : preg_split('/[\s;,|]+/', (string) $types, -1, PREG_SPLIT_NO_EMPTY);
        $known = [];
        $unknown = [];
        foreach ($types as $type) {
            $match = null;
            foreach (OvernightStop::HOOKUP_TYPES as $candidate) {
                if (strcasecmp(trim((string) $type), $candidate) === 0 || strcasecmp(trim((string) $type), $candidate . 'mp') === 0) {
                    $match = $candidate;
                }
            }
            $match === null ? $unknown[] = (string) $type : $known[$match] = true;
        }
        $values['hookup_types'] = array_values(array_intersect(OvernightStop::HOOKUP_TYPES, array_keys($known)));
        if ($unknown !== []) {
            $errors['hookup_types'] = 'Hookup types are ' . implode(', ', OvernightStop::HOOKUP_TYPES) . '; "' . mb_substr(implode(' ', $unknown), 0, 40) . '" isn\'t one.';
        } elseif ($values['hookup_types'] !== [] && $values['rv_hookups'] !== OvernightStop::YES) {
            $errors['hookup_types'] = 'Hookup types can only be given when RV hookups is yes.';
        }

        $sites = $text('sites');
        $values['sites'] = null;
        if ($sites !== '') {
            if (!ctype_digit($sites) || (int) $sites < 1 || (int) $sites > self::SITES_MAX) {
                $errors['sites'] = 'Give the number of RV sites as a whole number, 1 to ' . self::SITES_MAX . ', or leave it blank.';
            } else {
                $values['sites'] = (int) $sites;
            }
        }

        $url = $text('reservation_url');
        $values['reservation_url'] = $url === '' ? null : $url;
        if ($url !== '' && (mb_strlen($url) > self::URL_MAX || filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $url))) {
            $errors['reservation_url'] = 'The reservation link must be a web address starting with https:// (at most ' . self::URL_MAX . ' characters).';
        }

        $values['source'] = $text('source');
        if ($values['source'] === '' || mb_strlen($values['source']) > self::SOURCE_MAX) {
            $errors['source'] = 'Say where this came from (a call to the stop, a visit, the operator\'s permission…), at most ' . self::SOURCE_MAX . ' characters.';
        }

        $notes = $text('notes');
        $values['notes'] = $notes === '' ? null : $notes;
        if (mb_strlen($notes) > self::NOTES_MAX) {
            $errors['notes'] = 'Keep the notes to ' . self::NOTES_MAX . ' characters.';
        }

        $verified = $text('last_verified');
        if ($verified !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $verified);
            if ($date === false || $date->format('Y-m-d') !== $verified || $date > new \DateTimeImmutable('tomorrow')) {
                $errors['last_verified'] = 'Give the date it was last checked as YYYY-MM-DD, not in the future.';
            } else {
                $values['last_verified_at'] = $date->format('Y-m-d 00:00:00');
            }
        }

        return [$values, $errors];
    }

    private static function status(string $value, string $field, string $label, array &$errors): string
    {
        $value = strtolower($value);

        if ($value === '') {
            return OvernightStop::UNKNOWN;
        }

        if (!in_array($value, OvernightStop::STATUSES, true)) {
            $errors[$field] = $label . ' must be yes, no or unknown.';
            return OvernightStop::UNKNOWN;
        }

        return $value;
    }
}
