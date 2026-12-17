-- One Road Battle game. navigation_session_id is set for a game played during a drive, which
-- takes its location from the drive's route (the browser sends only how far along it is). A
-- standalone game has place_label, the town the user typed, and context_json, the names
-- Waypoint looked up for it (town, county, state, nearby landmarks). No coordinates are kept.
--
-- round_limit NULL is endless. theme NULL is mixed.
CREATE TABLE IF NOT EXISTS games (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    navigation_session_id INT NULL,
    status ENUM('setup', 'active', 'paused', 'finished') NOT NULL DEFAULT 'setup',
    round_limit SMALLINT UNSIGNED NULL,
    theme ENUM('history', 'sports', 'nature', 'food') NULL,
    place_label VARCHAR(200) NULL,
    context_json JSON NULL,
    started_at DATETIME NULL,
    ended_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (navigation_session_id) REFERENCES navigation_sessions(id) ON DELETE SET NULL,
    INDEX idx_user_status (user_id, status),
    INDEX idx_navigation (navigation_session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
