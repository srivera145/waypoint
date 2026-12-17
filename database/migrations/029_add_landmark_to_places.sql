-- Landmarks for Road Battle: named attractions, museums, viewpoints, monuments, memorials,
-- battlefields, forts, ruins, peaks, waterfalls, arches, hot springs, lakes and reservoirs
-- (scripts/import_places.php). Look Ahead never asks for this category.
ALTER TABLE places MODIFY category ENUM('fuel', 'food', 'rest_area', 'campground', 'dump_station', 'truck_stop', 'landmark') NOT NULL;
