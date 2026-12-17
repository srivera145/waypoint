<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * A place an RV driver can stop for the night (docs/overnight.md): curated at /admin/overnight,
 * from a CSV an admin provides, or made when a user first reports on a campground.
 *
 * rv_hookups is 'unknown' until an admin verifies it or three users agree (applyReports). Never
 * present 'unknown' as anything else. Public data, not per user.
 */
class OvernightStop
{
    public const YES = 'yes';
    public const NO = 'no';
    public const UNKNOWN = 'unknown';
    public const STATUSES = [self::YES, self::NO, self::UNKNOWN];

    public const HOOKUP_TYPES = ['30A', '50A', 'water', 'sewer'];

    /** Matching reports from different users that change a stop's hookup status. */
    public const REPORTS_TO_CHANGE = 3;

    /** The columns an admin (or a CSV row) sets. */
    public const EDITABLE = ['brand', 'name', 'lat', 'lng', 'rv_hookups', 'hookup_types', 'sites', 'reservable', 'reservation_url', 'source', 'notes', 'place_id', 'osm_ref', 'last_verified_at'];

    public static function find(int $id): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM overnight_stops WHERE id = ? LIMIT 1');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row ? self::hydrate($row) : null;
    }

    public static function findByOsmRef(string $osmRef): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM overnight_stops WHERE osm_ref = ? LIMIT 1');
        $statement->execute([$osmRef]);
        $row = $statement->fetch();

        return $row ? self::hydrate($row) : null;
    }

    /**
     * Stops in a box, retired ones left out.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $box [minLng, minLat, maxLng, maxLat]
     * @return list<array>
     */
    public static function inBox(array $box): array
    {
        [$minLng, $minLat, $maxLng, $maxLat] = $box;
        $statement = Database::connection()->prepare(
            'SELECT * FROM overnight_stops
             WHERE retired_at IS NULL AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?'
        );
        $statement->execute([$minLat, $maxLat, $minLng, $maxLng]);

        return array_map(self::hydrate(...), $statement->fetchAll());
    }

    /**
     * For the admin list: newest changes first, optionally narrowed by a search over name,
     * brand and source, and by status ('retired' lists only retired stops; otherwise they are
     * left out).
     *
     * @return array{rows: list<array>, total: int}
     */
    public static function search(string $query = '', ?string $status = null, int $limit = 50, int $offset = 0): array
    {
        $where = [];
        $params = [];

        if ($query !== '') {
            $where[] = '(name LIKE ? OR brand LIKE ? OR source LIKE ?)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
            array_push($params, $like, $like, $like);
        }

        if ($status === 'retired') {
            $where[] = 'retired_at IS NOT NULL';
        } else {
            $where[] = 'retired_at IS NULL';

            if (in_array($status, self::STATUSES, true)) {
                $where[] = 'rv_hookups = ?';
                $params[] = $status;
            }
        }

        $sql = ' FROM overnight_stops WHERE ' . implode(' AND ', $where);
        $count = Database::connection()->prepare('SELECT COUNT(*)' . $sql);
        $count->execute($params);
        $statement = Database::connection()->prepare('SELECT *' . $sql . ' ORDER BY updated_at DESC, id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset));
        $statement->execute($params);

        return ['rows' => array_map(self::hydrate(...), $statement->fetchAll()), 'total' => (int) $count->fetchColumn()];
    }

    /** @return array<string, array<string, int>> brand ('' for none) => rv_hookups => stops, retired left out */
    public static function countsByBrandAndStatus(): array
    {
        $rows = Database::connection()->query(
            "SELECT COALESCE(brand, '') AS brand, rv_hookups, COUNT(*) AS n FROM overnight_stops
             WHERE retired_at IS NULL GROUP BY COALESCE(brand, ''), rv_hookups ORDER BY brand"
        )->fetchAll();
        $counts = [];

        foreach ($rows as $row) {
            $counts[$row['brand']] ??= array_fill_keys(self::STATUSES, 0);
            $counts[$row['brand']][$row['rv_hookups']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @param array $values validated EDITABLE values (OvernightStopValidator)
     * @param bool $verifiedNow an admin has just checked them: last_verified_at is now, unless
     *                          the values give a date of their own
     */
    public static function create(array $values, bool $verifiedNow = false): int
    {
        $values = self::columns($values);

        // A known hookup status from an admin (by hand or in their CSV) is the admin's.
        if (($values['rv_hookups'] ?? self::UNKNOWN) !== self::UNKNOWN) {
            $values['status_source'] = 'admin';
        }

        $columns = array_keys($values);
        $placeholders = array_fill(0, count($columns), '?');

        if ($verifiedNow && !isset($values['last_verified_at'])) {
            $columns[] = 'last_verified_at';
            $placeholders[] = 'NOW()';
        }

        $statement = Database::connection()->prepare(
            'INSERT INTO overnight_stops (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')'
        );
        $statement->execute(array_values($values));

        return (int) Database::connection()->lastInsertId();
    }

    /** An admin's edit. A changed hookup status counts as the admin's (and as verified now). */
    public static function update(int $id, array $values): void
    {
        $before = self::find($id);
        $values = self::columns($values);

        // Hookup types only ever go with confirmed hookups.
        if (isset($values['rv_hookups']) && $values['rv_hookups'] !== self::YES) {
            $values['hookup_types'] = '';
        }

        $sets = array_map(static fn (string $column): string => $column . ' = ?', array_keys($values));

        if ($before !== null && isset($values['rv_hookups']) && $values['rv_hookups'] !== $before['rv_hookups']) {
            $sets[] = "status_source = 'admin'";

            if (!array_key_exists('last_verified_at', $values)) {
                $sets[] = 'last_verified_at = NOW()';
            }
        }

        $statement = Database::connection()->prepare('UPDATE overnight_stops SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $statement->execute([...array_values($values), $id]);
    }

    /** An admin has checked the stop as it stands. Reports from before now stop counting. */
    public static function verify(int $id): void
    {
        Database::connection()->prepare("UPDATE overnight_stops SET last_verified_at = NOW(), status_source = 'admin' WHERE id = ?")->execute([$id]);
    }

    public static function retire(int $id): void
    {
        Database::connection()->prepare('UPDATE overnight_stops SET retired_at = NOW() WHERE id = ? AND retired_at IS NULL')->execute([$id]);
    }

    public static function restore(int $id): void
    {
        Database::connection()->prepare('UPDATE overnight_stops SET retired_at = NULL WHERE id = ?')->execute([$id]);
    }

    /**
     * The stop for a campground in the places table, made on first use: its name, place and
     * position, every status unknown.
     */
    public static function forPlace(array $place): array
    {
        $osmRef = $place['osm_type'] . ':' . $place['osm_id'];
        $existing = self::findByOsmRef($osmRef);

        if ($existing !== null) {
            return $existing;
        }

        Database::connection()->prepare(
            'INSERT IGNORE INTO overnight_stops (place_id, osm_ref, brand, name, lat, lng, source) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $place['id'] ?? null,
            $osmRef,
            $place['brand'] ?? null,
            mb_substr((string) ($place['name'] ?? 'Campground'), 0, 200),
            round((float) $place['lat'], 7),
            round((float) $place['lng'], 7),
            'OpenStreetMap',
        ]);

        return self::findByOsmRef($osmRef);
    }

    /**
     * Counts the reports given since the stop was last verified (all of them if never) and,
     * when REPORTS_TO_CHANGE or more say the same thing and outnumber the other answer, makes
     * that the stop's status: verified now, by reports, so the count starts again. Hookup types
     * go when the answer is no. Returns the stop's status afterwards.
     */
    public static function applyReports(int $id): string
    {
        $connection = Database::connection();
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare('SELECT * FROM overnight_stops WHERE id = ? FOR UPDATE');
            $statement->execute([$id]);
            $stop = $statement->fetch();

            if (!$stop) {
                $connection->commit();
                return self::UNKNOWN;
            }

            $tally = $connection->prepare(
                'SELECT SUM(has_hookups = 1) AS yes, SUM(has_hookups = 0) AS no FROM overnight_reports
                 WHERE overnight_stop_id = ? AND (? IS NULL OR updated_at > ?)'
            );
            $tally->execute([$id, $stop['last_verified_at'], $stop['last_verified_at']]);
            $counts = $tally->fetch();
            $yes = (int) ($counts['yes'] ?? 0);
            $no = (int) ($counts['no'] ?? 0);
            $answer = match (true) {
                $yes >= self::REPORTS_TO_CHANGE && $yes > $no => self::YES,
                $no >= self::REPORTS_TO_CHANGE && $no > $yes => self::NO,
                default => null,
            };

            if ($answer !== null) {
                $connection->prepare(
                    "UPDATE overnight_stops SET rv_hookups = ?, status_source = 'reports', last_verified_at = NOW()"
                    . ($answer === self::NO ? ", hookup_types = ''" : '') . ' WHERE id = ?'
                )->execute([$answer, $id]);
            }

            $connection->commit();

            return $answer ?? (string) $stop['rv_hookups'];
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    /** @return array{yes: int, no: int} reports that would count now (since the last verification) */
    public static function pendingReports(array $stop): array
    {
        $statement = Database::connection()->prepare(
            'SELECT SUM(has_hookups = 1) AS yes, SUM(has_hookups = 0) AS no FROM overnight_reports
             WHERE overnight_stop_id = ? AND (? IS NULL OR updated_at > ?)'
        );
        $statement->execute([$stop['id'], $stop['last_verified_at'], $stop['last_verified_at']]);
        $counts = $statement->fetch() ?: [];

        return ['yes' => (int) ($counts['yes'] ?? 0), 'no' => (int) ($counts['no'] ?? 0)];
    }

    /** "Love's", or the name: how a stop is spoken and listed. */
    public static function displayName(array $stop): string
    {
        return (string) ($stop['name'] !== '' ? $stop['name'] : ($stop['brand'] ?? 'Overnight stop'));
    }

    private static function columns(array $values): array
    {
        $values = array_intersect_key($values, array_flip(self::EDITABLE));

        if (array_key_exists('hookup_types', $values)) {
            $values['hookup_types'] = implode(',', array_values(array_intersect(self::HOOKUP_TYPES, (array) $values['hookup_types'])));
        }

        return $values;
    }

    private static function hydrate(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['place_id'] = $row['place_id'] === null ? null : (int) $row['place_id'];
        $row['lat'] = (float) $row['lat'];
        $row['lng'] = (float) $row['lng'];
        $row['sites'] = $row['sites'] === null ? null : (int) $row['sites'];
        $row['hookup_types'] = array_values(array_filter(explode(',', (string) $row['hookup_types'])));

        return $row;
    }
}
