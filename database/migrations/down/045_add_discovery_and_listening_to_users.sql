ALTER TABLE trivia_generation_usage DROP COLUMN facts;
-- Who had rest areas on before can't be told apart from who got them here, so they stay on.
ALTER TABLE users
    MODIFY spoken_categories SET('construction', 'truck_stops', 'fuel_gaps', 'rest_areas', 'campgrounds', 'overnight')
        NOT NULL DEFAULT 'construction,truck_stops,fuel_gaps',
    DROP COLUMN listen_seconds,
    DROP COLUMN fun_facts;
