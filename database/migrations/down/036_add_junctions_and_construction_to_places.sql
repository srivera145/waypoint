DELETE FROM places WHERE category IN ('junction', 'construction');
ALTER TABLE places MODIFY category ENUM('fuel', 'food', 'rest_area', 'campground', 'dump_station', 'truck_stop', 'landmark') NOT NULL;
