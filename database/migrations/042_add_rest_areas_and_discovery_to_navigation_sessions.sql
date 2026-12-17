-- Worked out once per route (a reroute or a new leg makes a new one), so Look Ahead and
-- Discovery don't redo it on every request:
--   rest_areas_json  the rest areas along the route that serve its direction of travel, and
--                    those left out with why (RestAreaService); keyed to the route's polyline
--   discovery_json   where the route crosses into a state, enters a town or passes a landmark,
--                    for spoken fun facts (DiscoveryPlanner); keyed the same way
ALTER TABLE navigation_sessions
    ADD COLUMN rest_areas_json JSON NULL AFTER stop_json,
    ADD COLUMN discovery_json JSON NULL AFTER rest_areas_json;
