-- Which direction of travel each rest area serves, as worked out from the road network
-- (RestAreaDirections): from a point on the route's own carriageway before the rest area, can
-- a vehicle drive in, and come back out onto that same carriageway after it, without turning
-- around? One row per rest area and direction of travel (the route's heading there, degrees
-- clockwise from north), kept as a cache and as the record of what was left out and why.
--
--   serves         reachable from this carriageway and back onto it: shown and announced
--   other_way      only reachable by turning around: it serves the other direction
--   unknown        the check couldn't say (no access road found, routing failed, or the
--                  name says another direction than the road network): never shown
-- name_direction is what the rest area's own OSM name or tags say ("Eastbound"), when they say.
CREATE TABLE IF NOT EXISTS rest_area_checks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    place_id INT NOT NULL,
    heading SMALLINT UNSIGNED NOT NULL,
    result ENUM('serves', 'other_way', 'unknown') NOT NULL,
    reason VARCHAR(160) NOT NULL,
    detour_m INT NULL,
    backtrack_m INT NULL,
    name_direction ENUM('north', 'south', 'east', 'west') NULL,
    checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_place (place_id, heading),
    INDEX idx_result (result, checked_at),
    FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
