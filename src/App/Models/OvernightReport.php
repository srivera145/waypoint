<?php

namespace Keel\App\Models;

use Keel\Core\Database;

/**
 * A user's answer to "Did this place have RV hookups?" for one overnight stop. One per user per
 * stop: answering again replaces the answer (and counts as given now). Only matching answers
 * from three different users change the stop (OvernightStop::applyReports).
 */
class OvernightReport
{
    public static function record(int $stopId, int $userId, bool $hasHookups): void
    {
        Database::connection()->prepare(
            'INSERT INTO overnight_reports (overnight_stop_id, user_id, has_hookups) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE has_hookups = VALUES(has_hookups), updated_at = NOW()'
        )->execute([$stopId, $userId, $hasHookups ? 1 : 0]);
    }

    /** The user's own answer for a stop, or null. */
    public static function forUser(int $stopId, int $userId): ?bool
    {
        $statement = Database::connection()->prepare('SELECT has_hookups FROM overnight_reports WHERE overnight_stop_id = ? AND user_id = ?');
        $statement->execute([$stopId, $userId]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (bool) $value;
    }
}
