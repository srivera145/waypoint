<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * A turn-by-turn drive. Every query names the user, so another user's drive is never found.
 * No GPS position is stored: see database/migrations/019_create_navigation_sessions_table.sql.
 */
class NavigationSession
{
    public const ACTIVE = 'active';
    public const COMPLETED = 'completed';
    public const ABANDONED = 'abandoned';
    public const STATUSES = [self::ACTIVE, self::COMPLETED, self::ABANDONED];

    /** The statuses a drive can end with. */
    public const END_STATUSES = [self::COMPLETED, self::ABANDONED];

    public static function findForUser(int $id, int $userId): ?array
    {
        $statement = Database::connection()->prepare('SELECT * FROM navigation_sessions WHERE id = ? AND user_id = ? LIMIT 1');
        $statement->execute([$id, $userId]);

        return $statement->fetch() ?: null;
    }

    /** The id of the user's drive still marked active, if any (the newest when, oddly, there are several). */
    public static function activeIdForUser(int $userId): ?int
    {
        $statement = Database::connection()->prepare("SELECT id FROM navigation_sessions WHERE user_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
        $statement->execute([$userId]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * preferences and route are arrays, stored as JSON. Returns the new id, or null when the
     * vehicle, the trip or the saved route given is not the user's.
     */
    public static function create(int $userId, array $attributes): ?int
    {
        $vehicleId = (int) ($attributes['vehicle_id'] ?? 0);
        $tripId = isset($attributes['trip_id']) ? (int) $attributes['trip_id'] : null;
        $savedRouteId = isset($attributes['saved_route_id']) ? (int) $attributes['saved_route_id'] : null;

        if (Vehicle::findForUser($vehicleId, $userId) === null
            || ($tripId !== null && Trip::findForUser($tripId, $userId) === null)
            || ($savedRouteId !== null && SavedRoute::findForUser($savedRouteId, $userId) === null)) {
            return null;
        }

        $statement = Database::connection()->prepare(
            'INSERT INTO navigation_sessions
                (user_id, vehicle_id, trip_id, saved_route_id, destination_label, destination_lat, destination_lng, preferences_json, route_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $userId,
            $vehicleId,
            $tripId,
            $savedRouteId,
            (string) $attributes['destination_label'],
            round((float) $attributes['destination_lat'], 6),
            round((float) $attributes['destination_lng'], 6),
            json_encode($attributes['preferences'] ?? [], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            json_encode($attributes['route'] ?? [], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Ends every active drive of the user's except $exceptId, as abandoned. A drive left open
     * (the tab closed mid-route) ends when the next one starts.
     */
    public static function abandonActiveForUser(int $userId, int $exceptId = 0): void
    {
        $statement = Database::connection()->prepare(
            "UPDATE navigation_sessions SET status = 'abandoned', ended_at = NOW(), route_json = NULL, lookahead_sim_json = NULL
             WHERE user_id = ? AND status = 'active' AND id <> ?"
        );
        $statement->execute([$userId, $exceptId]);
    }

    /**
     * Takes the drive's one reroute per $intervalS seconds, atomically, so two requests racing
     * cannot both get one. False when the last was too recent, or the drive is not the user's
     * or not active.
     */
    public static function claimReroute(int $id, int $userId, int $intervalS): bool
    {
        $statement = Database::connection()->prepare(
            "UPDATE navigation_sessions SET last_reroute_at = NOW(3)
             WHERE id = ? AND user_id = ? AND status = 'active'
               AND (last_reroute_at IS NULL OR last_reroute_at <= NOW(3) - INTERVAL ? SECOND)"
        );
        $statement->execute([$id, $userId, max(1, $intervalS)]);

        return $statement->rowCount() > 0;
    }

    /** Seconds until the drive may reroute again; 0 when it may now. */
    public static function secondsUntilReroute(int $id, int $userId, int $intervalS): int
    {
        $statement = Database::connection()->prepare(
            'SELECT GREATEST(0, CEIL(? - TIMESTAMPDIFF(MICROSECOND, last_reroute_at, NOW(3)) / 1000000))
             FROM navigation_sessions WHERE id = ? AND user_id = ? AND last_reroute_at IS NOT NULL'
        );
        $statement->execute([$intervalS, $id, $userId]);

        return (int) ($statement->fetchColumn() ?: 0);
    }

    /** Counts a reroute that produced a route. Returns the new count. */
    public static function recordReroute(int $id, int $userId): int
    {
        $statement = Database::connection()->prepare(
            'UPDATE navigation_sessions SET reroute_count = reroute_count + 1 WHERE id = ? AND user_id = ?'
        );
        $statement->execute([$id, $userId]);

        return (int) (self::findForUser($id, $userId)['reroute_count'] ?? 0);
    }

    /**
     * Ends an active drive with $status and the distance the browser measured, and drops its
     * route. False when the drive is not the user's or has already ended.
     */
    public static function end(int $id, int $userId, string $status, ?int $distanceDrivenM): bool
    {
        if (!in_array($status, self::END_STATUSES, true)) {
            throw new \InvalidArgumentException("A drive cannot end as {$status}.");
        }

        $statement = Database::connection()->prepare(
            "UPDATE navigation_sessions SET status = ?, ended_at = NOW(), distance_driven_m = ?, route_json = NULL, lookahead_sim_json = NULL
             WHERE id = ? AND user_id = ? AND status = 'active'"
        );
        $statement->execute([$status, $distanceDrivenM, $id, $userId]);

        return $statement->rowCount() > 0;
    }

    /**
     * Replaces an active drive's route (after a reroute), so Look Ahead and a reload both see
     * the route being driven now. False when the drive is not the user's or not active.
     */
    public static function updateRoute(int $id, int $userId, array $route): bool
    {
        $statement = Database::connection()->prepare(
            "UPDATE navigation_sessions SET route_json = ? WHERE id = ? AND user_id = ? AND status = 'active'"
        );
        $statement->execute([json_encode($route, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $id, $userId]);

        return $statement->rowCount() > 0;
    }

    /**
     * Like updateRoute, but only while the stored route is still $expectedJson (the route_json
     * that was read): adding something to a route never undoes a reroute that came in meanwhile.
     */
    public static function updateRouteIfUnchanged(int $id, int $userId, string $expectedJson, array $route): bool
    {
        $statement = Database::connection()->prepare(
            // By hash: the column's collation would compare polylines ignoring case.
            "UPDATE navigation_sessions SET route_json = ? WHERE id = ? AND user_id = ? AND status = 'active' AND SHA2(route_json, 256) = ?"
        );
        $statement->execute([json_encode($route, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $id, $userId, hash('sha256', $expectedJson)]);

        return $statement->rowCount() > 0;
    }

    /** The simulator's Look Ahead injections for this drive (development only). */
    public static function simulation(array $session): array
    {
        $injections = json_decode((string) ($session['lookahead_sim_json'] ?? ''), true);

        return is_array($injections) ? array_values(array_filter($injections, 'is_array')) : [];
    }

    public static function saveSimulation(int $id, int $userId, array $injections): void
    {
        $statement = Database::connection()->prepare(
            "UPDATE navigation_sessions SET lookahead_sim_json = ? WHERE id = ? AND user_id = ? AND status = 'active'"
        );
        $statement->execute([json_encode(array_values($injections), JSON_THROW_ON_ERROR), $id, $userId]);
    }

    /** The route being driven (the start route, or the latest reroute), or null once it has ended. */
    public static function route(array $session): ?array
    {
        $route = json_decode((string) ($session['route_json'] ?? ''), true);

        return is_array($route) && $route !== [] ? $route : null;
    }

    /**
     * The stop on the way, if one was chosen: {ref, label, lat, lng, arrived}. While it is set
     * and not yet arrived at, the route runs to it. The place's own coordinates, never a position.
     *
     * @return ?array{ref: string, label: string, lat: float, lng: float, arrived: bool}
     */
    public static function stop(array $session): ?array
    {
        $stop = json_decode((string) ($session['stop_json'] ?? ''), true);

        if (!is_array($stop) || !isset($stop['ref'], $stop['label'], $stop['lat'], $stop['lng'])) {
            return null;
        }

        return [
            'ref' => (string) $stop['ref'],
            'label' => (string) $stop['label'],
            'lat' => (float) $stop['lat'],
            'lng' => (float) $stop['lng'],
            'arrived' => (bool) ($stop['arrived'] ?? false),
        ];
    }

    /** True while the route runs to a stop not yet reached. */
    public static function headingToStop(array $session): bool
    {
        $stop = self::stop($session);

        return $stop !== null && !$stop['arrived'];
    }

    /**
     * Sets (or with null, clears) the stop and the route together. False when the drive is not
     * the user's or not active.
     */
    public static function updateStopAndRoute(int $id, int $userId, ?array $stop, array $route): bool
    {
        $statement = Database::connection()->prepare(
            "UPDATE navigation_sessions SET stop_json = ?, route_json = ? WHERE id = ? AND user_id = ? AND status = 'active'"
        );
        $statement->execute([
            $stop === null ? null : json_encode($stop, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            json_encode($route, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            $id,
            $userId,
        ]);

        return $statement->rowCount() > 0;
    }

    /**
     * A JSON column worked out once per route (rest_areas_json, discovery_json), or null when
     * it is missing or was worked out for another route ($routeKey: RestAreaService::routeKey()).
     */
    public static function perRoute(array $session, string $column, string $routeKey): ?array
    {
        if (!in_array($column, ['rest_areas_json', 'discovery_json'], true)) {
            throw new \InvalidArgumentException('Not a per-route column.');
        }

        $decoded = json_decode((string) ($session[$column] ?? ''), true);

        return is_array($decoded) && ($decoded['route_key'] ?? null) === $routeKey ? $decoded : null;
    }

    /** Stores a per-route column, unless the route changed meanwhile (then it is left for the new one). */
    public static function savePerRoute(int $id, int $userId, string $column, array $value): bool
    {
        if (!in_array($column, ['rest_areas_json', 'discovery_json'], true)) {
            throw new \InvalidArgumentException('Not a per-route column.');
        }

        $statement = Database::connection()->prepare(
            "UPDATE navigation_sessions SET {$column} = ? WHERE id = ? AND user_id = ? AND status = 'active'"
        );
        $statement->execute([json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE), $id, $userId]);

        return $statement->rowCount() > 0;
    }

    public static function preferences(array $session): array
    {
        $preferences = json_decode((string) ($session['preferences_json'] ?? ''), true);

        return is_array($preferences) ? $preferences : [];
    }
}
