-- 'overnight' is the sixth member (bit 32): cleared first, so the narrower SET fits every row.
UPDATE users SET spoken_categories = spoken_categories & ~32;
ALTER TABLE users MODIFY spoken_categories SET('construction', 'truck_stops', 'fuel_gaps', 'rest_areas', 'campgrounds')
    NOT NULL DEFAULT 'construction,truck_stops,fuel_gaps';
