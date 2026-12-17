<?php

namespace Keel\App\Services\Overnight;

use Keel\App\Models\OvernightStop;
use Keel\App\Services\LookAhead\RouteLine;
use Keel\Core\Database;

/**
 * Imports overnight stops from a CSV an admin provides (/admin/overnight/import). The first row
 * names the columns (any order, any case): name, lat, lng and source are required; brand,
 * rv_hookups, hookup_types, sites, reservable, reservation_url, notes and last_verified are
 * optional. docs/overnight.md has a sample.
 *
 * Each row is checked on its own (OvernightStopValidator). A bad row is reported by its row
 * number with what to fix, and not imported; the good rows are. A row with the same name as a
 * current stop within MATCH_M updates that stop instead of adding another, so importing the
 * same file twice changes nothing; only the columns the file has are changed, so a file of
 * names, places and statuses leaves the rest of each stop alone. Good rows go in together, in
 * one transaction.
 */
class OvernightImporter
{
    public const REQUIRED = ['name', 'lat', 'lng', 'source'];
    public const OPTIONAL = ['brand', 'rv_hookups', 'hookup_types', 'sites', 'reservable', 'reservation_url', 'notes', 'last_verified'];

    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 2_000_000;

    /** Same name this close: the same stop. */
    public const MATCH_M = 150.0;

    public function __construct(private ?PlaceLink $link = null)
    {
        $this->link ??= new PlaceLink();
    }

    /**
     * @return array{created: int, updated: int, unchanged: int, rejected: list<array{row: int, name: string, errors: list<string>}>, problem: ?string, ignored_columns: list<string>}
     */
    public function import(string $csv): array
    {
        $report = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'rejected' => [], 'problem' => null, 'ignored_columns' => []];

        if (strlen($csv) > self::MAX_BYTES) {
            return ['problem' => 'The file is over 2 MB. Split it into smaller files.'] + $report;
        }

        $stream = fopen('php://temp', 'w+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($stream);
        $header = fgetcsv($stream, escape: '');

        if (!is_array($header) || $header === [null]) {
            return ['problem' => 'The file is empty. The first row must name the columns: ' . implode(', ', self::REQUIRED) . ', and any of ' . implode(', ', self::OPTIONAL) . '.'] + $report;
        }

        $columns = array_map(static fn ($name): string => strtolower(trim((string) $name)), $header);
        $missing = array_values(array_diff(self::REQUIRED, $columns));

        if ($missing !== []) {
            return ['problem' => 'The first row must name the columns ' . implode(', ', self::REQUIRED) . '. Missing: ' . implode(', ', $missing) . '.'] + $report;
        }

        // Value keys a row may change: those of the columns the file has.
        $present = array_map(static fn (string $column): string => $column === 'last_verified' ? 'last_verified_at' : $column, array_intersect($columns, [...self::REQUIRED, ...self::OPTIONAL]));
        $report['ignored_columns'] = array_values(array_filter(array_diff($columns, self::REQUIRED, self::OPTIONAL), static fn (string $c): bool => $c !== ''));
        $rows = [];
        $number = 1;

        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            $number++;

            if ($cells === [null] || implode('', array_map('trim', array_map('strval', $cells))) === '') {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                return ['problem' => 'The file has more than ' . self::MAX_ROWS . ' rows. Split it into smaller files.'] + $report;
            }

            $input = [];
            foreach ($columns as $index => $column) {
                $input[$column] = $cells[$index] ?? '';
            }

            $rows[] = [$number, $input, count($cells) > count($columns)];
        }

        fclose($stream);
        $accepted = [];

        foreach ($rows as [$number, $input, $extraCells]) {
            [$values, $errors] = OvernightStopValidator::validate($input);

            if ($extraCells) {
                $errors['row'] = 'This row has more cells than the first row has columns (a comma inside a value needs quotes).';
            }

            foreach ($accepted as $earlier) {
                if ($errors === [] && self::sameStop($earlier[1], $values)) {
                    $errors['row'] = 'Repeats row ' . $earlier[0] . ' (same name and place).';
                }
            }

            if ($errors !== []) {
                $report['rejected'][] = ['row' => $number, 'name' => mb_substr(trim((string) ($input['name'] ?? '')), 0, 60), 'errors' => array_values($errors)];
                continue;
            }

            $accepted[] = [$number, $values];
        }

        $connection = Database::connection();
        $connection->beginTransaction();

        try {
            foreach ($accepted as [, $values]) {
                $existing = $this->existing($values);

                if ($existing === null) {
                    OvernightStop::create($values + $this->link->find($values));
                    $report['created']++;
                } elseif (self::changes($existing, array_intersect_key($values, array_flip($present))) === []) {
                    $report['unchanged']++;
                } else {
                    OvernightStop::update($existing['id'], self::changes($existing, array_intersect_key($values, array_flip($present))));
                    $report['updated']++;
                }
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return $report;
    }

    /** The current stop this row is, if any: same name, within MATCH_M. */
    private function existing(array $values): ?array
    {
        $dLat = self::MATCH_M / 111195;
        $dLng = $dLat / max(0.01, cos(deg2rad($values['lat'])));

        foreach (OvernightStop::inBox([$values['lng'] - $dLng, $values['lat'] - $dLat, $values['lng'] + $dLng, $values['lat'] + $dLat]) as $stop) {
            if (self::sameStop($stop, $values)) {
                return $stop;
            }
        }

        return null;
    }

    private static function sameStop(array $a, array $b): bool
    {
        return mb_strtolower($a['name']) === mb_strtolower($b['name'])
            && RouteLine::distance([$a['lat'], $a['lng']], [$b['lat'], $b['lng']]) <= self::MATCH_M;
    }

    /** The row's values that differ from the stop's. */
    private static function changes(array $stop, array $values): array
    {
        $changes = [];

        foreach ($values as $key => $value) {
            $current = $stop[$key] ?? null;
            $same = match ($key) {
                'lat', 'lng' => abs((float) $current - (float) $value) < 1e-7,
                'last_verified_at' => substr((string) $current, 0, 10) === substr((string) $value, 0, 10),
                default => $current === $value,
            };

            if (!$same) {
                $changes[$key] = $value;
            }
        }

        return $changes;
    }
}
