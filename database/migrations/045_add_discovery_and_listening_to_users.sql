-- fun_facts: how often the driving view speaks a fun fact (Discovery): off, occasional (at most
-- one every 20 minutes) or regular (one every 10). listen_seconds: how long Road Battle listens
-- for answers, 8, 12 or 16; NULL is the server's default (TRIVIA_LISTEN_SECONDS, 12).
-- Rest areas are now announced by default, and turned on for everyone: only rest areas that
-- serve the driver's direction of travel are said.
ALTER TABLE users
    ADD COLUMN fun_facts ENUM('off', 'occasional', 'regular') NOT NULL DEFAULT 'occasional' AFTER spoken_categories,
    ADD COLUMN listen_seconds TINYINT UNSIGNED NULL AFTER fun_facts,
    MODIFY spoken_categories SET('construction', 'truck_stops', 'fuel_gaps', 'rest_areas', 'campgrounds', 'overnight')
        NOT NULL DEFAULT 'construction,truck_stops,fuel_gaps,rest_areas';

UPDATE users SET spoken_categories = spoken_categories | 8;

-- Facts written per user per day, next to the questions: their own daily cap (FACTS_DAILY_LIMIT).
ALTER TABLE trivia_generation_usage ADD COLUMN facts INT UNSIGNED NOT NULL DEFAULT 0 AFTER questions;
