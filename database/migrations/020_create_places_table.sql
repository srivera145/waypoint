-- Places along a route for Look Ahead: fuel, food, rest areas, campgrounds, dump stations and
-- truck stops, imported from the same OpenStreetMap PBF Valhalla builds from
-- (scripts/import_places.php, docs/places-import.md). Public map data, so not per user.
--
-- location is lng/lat (MariaDB keeps x = longitude for SRID 4326); lat and lng repeat it as
-- plain numbers. tags holds only the OSM tags Waypoint reads. One row per OSM object, so
-- re-running the import updates rows instead of adding them.
CREATE TABLE IF NOT EXISTS places (
    id INT AUTO_INCREMENT PRIMARY KEY,
    osm_type ENUM('node', 'way', 'relation') NOT NULL,
    osm_id BIGINT UNSIGNED NOT NULL,
    category ENUM('fuel', 'food', 'rest_area', 'campground', 'dump_station', 'truck_stop') NOT NULL,
    name VARCHAR(200) NULL,
    brand VARCHAR(200) NULL,
    lat DECIMAL(10,7) NOT NULL,
    lng DECIMAL(10,7) NOT NULL,
    location POINT REF_SYSTEM_ID=4326 NOT NULL,
    tags JSON NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_osm (osm_type, osm_id),
    SPATIAL INDEX idx_location (location),
    INDEX idx_category (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
