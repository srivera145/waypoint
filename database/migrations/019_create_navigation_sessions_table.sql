-- One turn-by-turn drive. No GPS position is ever stored here: only where the drive was going,
-- how it was planned, and totals the browser reports at the end. Reroutes send a position to
-- the server, which plans from it and forgets it.
--
-- route_json is the route being driven: the one it started on (from the route cache or a saved
-- route), replaced on each reroute, so the driving view survives a reload and Look Ahead reads the
-- current route. It is cleared when the drive ends. last_reroute_at only
-- enforces one reroute per 10 seconds.
--
-- vehicle_id is CASCADE, unlike trips and saved routes: a drive's history is not worth
-- blocking a vehicle's deletion over.
CREATE TABLE IF NOT EXISTS navigation_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    vehicle_id INT NOT NULL,
    trip_id INT NULL,
    saved_route_id INT NULL,
    destination_label VARCHAR(200) NOT NULL,
    destination_lat DECIMAL(9,6) NOT NULL,
    destination_lng DECIMAL(9,6) NOT NULL,
    preferences_json JSON NOT NULL,
    route_json MEDIUMTEXT NULL,
    status ENUM('active', 'completed', 'abandoned') NOT NULL DEFAULT 'active',
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at DATETIME NULL,
    reroute_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_reroute_at DATETIME(3) NULL,
    distance_driven_m INT UNSIGNED NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE,
    FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE SET NULL,
    FOREIGN KEY (saved_route_id) REFERENCES saved_routes(id) ON DELETE SET NULL,
    INDEX idx_user_status (user_id, status),
    INDEX idx_vehicle (vehicle_id),
    INDEX idx_trip (trip_id),
    INDEX idx_saved_route (saved_route_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
