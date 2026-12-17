-- Answers from outside data providers (weather, traffic), kept briefly so a Look Ahead refresh
-- does not ask again. cache_key is a SHA-256 of the provider, what was asked and, when the
-- answer may only be kept for one user, that user.
--
-- user_id NULL: public data any user may be served from cache (NWS gridpoints, forecasts and
-- alerts, keyed on coarse grid cells and zones, never on a route). user_id set: the provider's
-- terms allow caching only for the client that asked (TomTom), so the row is that user's.
CREATE TABLE IF NOT EXISTS provider_cache (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cache_key CHAR(64) NOT NULL,
    user_id INT NULL,
    payload MEDIUMTEXT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_key (cache_key),
    INDEX idx_user (user_id),
    INDEX idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
