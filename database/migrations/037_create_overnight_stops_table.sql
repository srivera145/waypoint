-- Places an RV driver can stop for the night (docs/overnight.md). Curated by Waypoint's admins at
-- /admin/overnight, added by hand or from a CSV they provide, and only from sources Waypoint may
-- use: nothing here is scraped from a company's website. A campground from the places table gets
-- a row the first time a user reports on it.
--
-- rv_hookups stays 'unknown' until an admin verifies it or three users' reports agree
-- (overnight_reports); status_source says which. hookup_types is only ever set with
-- rv_hookups 'yes'. place_id links to the OpenStreetMap place it is, where there is one;
-- osm_ref ("node:123") keeps the link through a places re-import.
CREATE TABLE IF NOT EXISTS overnight_stops (
    id INT AUTO_INCREMENT PRIMARY KEY,
    place_id INT NULL,
    osm_ref VARCHAR(40) NULL,
    brand VARCHAR(80) NULL,
    name VARCHAR(200) NOT NULL,
    lat DECIMAL(10,7) NOT NULL,
    lng DECIMAL(10,7) NOT NULL,
    rv_hookups ENUM('yes', 'no', 'unknown') NOT NULL DEFAULT 'unknown',
    hookup_types SET('30A', '50A', 'water', 'sewer') NOT NULL DEFAULT '',
    sites SMALLINT UNSIGNED NULL,
    reservable ENUM('yes', 'no', 'unknown') NOT NULL DEFAULT 'unknown',
    reservation_url VARCHAR(500) NULL,
    source VARCHAR(120) NOT NULL,
    status_source ENUM('admin', 'reports') NULL,
    notes VARCHAR(500) NULL,
    last_verified_at DATETIME NULL,
    retired_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_osm_ref (osm_ref),
    INDEX idx_lat_lng (lat, lng),
    INDEX idx_place (place_id),
    FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
