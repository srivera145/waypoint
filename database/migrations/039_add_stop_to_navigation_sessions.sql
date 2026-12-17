-- A stop on the way: a place to stay the night, chosen during the drive. While it is set the
-- route runs to it (reroutes too); on arriving, the drive goes on to destination_* from the
-- stop. {"ref": "stop:12" | "osm:node:123", "label": ..., "lat": ..., "lng": ...}: the place's
-- own coordinates, never a GPS position.
ALTER TABLE navigation_sessions ADD COLUMN stop_json JSON NULL AFTER destination_lng;
