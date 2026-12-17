-- Overnight stops with confirmed RV hookups can be announced too (off by default).
ALTER TABLE users MODIFY spoken_categories SET('construction', 'truck_stops', 'fuel_gaps', 'rest_areas', 'campgrounds', 'overnight')
    NOT NULL DEFAULT 'construction,truck_stops,fuel_gaps';
