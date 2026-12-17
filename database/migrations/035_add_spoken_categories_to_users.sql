-- Which kinds of place and roadwork the driving view announces on its own, on top of the
-- warnings it always says while spoken alerts are on (closures, accidents, severe weather).
-- Construction, truck stops and fuel gaps by default; rest areas and campgrounds when chosen.
ALTER TABLE users ADD COLUMN spoken_categories SET('construction', 'truck_stops', 'fuel_gaps', 'rest_areas', 'campgrounds')
    NOT NULL DEFAULT 'construction,truck_stops,fuel_gaps' AFTER spoken_alerts;
