-- Two more kinds of OpenStreetMap object for Look Ahead (scripts/import_places.php):
--   junction      a numbered motorway exit (highway=motorway_junction with a ref): gives a
--                 truck stop its exit number
--   construction  a road under construction (highway=construction, or a road tagged
--                 construction=*): "reported construction", which OSM may not have caught up
--                 with. Its line, simplified, is in tags._line.
ALTER TABLE places MODIFY category ENUM('fuel', 'food', 'rest_area', 'campground', 'dump_station', 'truck_stop', 'landmark', 'junction', 'construction') NOT NULL;
