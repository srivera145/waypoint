-- Discovery's fun facts, spoken while driving through a state, a town, or past a landmark.
-- Shared by every user, like trivia_questions: nothing here says who heard or caused a fact.
--
-- place_ref is what the fact is about: "state:texas", "town:texas:el-paso", or a landmark
-- "osm:way123". region_key is where it belongs, as for trivia ("texas", "texas:el-paso-county").
-- Facts are written by a model and can be wrong: each "that's wrong" from a different user adds
-- to flag_count (fact_flags), and at 3 the status becomes retired and it is never said again.
-- A time-sensitive fact has an expires_at, the first day it may no longer be true.
CREATE TABLE IF NOT EXISTS place_facts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    place_ref VARCHAR(200) NOT NULL,
    region_key VARCHAR(120) NOT NULL,
    place_name VARCHAR(200) NOT NULL,
    category ENUM('history', 'geography', 'science', 'food', 'sports', 'pop_culture', 'nature') NOT NULL,
    fact VARCHAR(400) NOT NULL,
    confidence DECIMAL(3,2) NOT NULL,
    time_sensitive TINYINT(1) NOT NULL DEFAULT 0,
    expires_at DATE NULL,
    flag_count INT UNSIGNED NOT NULL DEFAULT 0,
    times_used INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('active', 'retired') NOT NULL DEFAULT 'active',
    model VARCHAR(80) NOT NULL,
    fact_hash CHAR(40) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_fact (fact_hash),
    INDEX idx_place (place_ref, status),
    INDEX idx_review (status, flag_count),
    INDEX idx_expires (status, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
