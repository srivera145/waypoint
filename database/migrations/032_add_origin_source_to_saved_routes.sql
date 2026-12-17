-- Where a saved route's start came from: 'device' when it was the user's own location
-- ("Locate me" / "Your location"), 'place' when it was a place the user picked. A 'device'
-- route's "Plan this trip again" plans from where the user is now (/map?...&from=current),
-- so that old position never goes into a URL. Routes saved before this are all 'place'.
ALTER TABLE saved_routes ADD COLUMN origin_source ENUM('device', 'place') NOT NULL DEFAULT 'place' AFTER vehicle_id;
