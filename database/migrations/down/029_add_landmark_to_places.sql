DELETE FROM places WHERE category = 'landmark';
ALTER TABLE places MODIFY category ENUM('fuel', 'food', 'rest_area', 'campground', 'dump_station', 'truck_stop') NOT NULL;
