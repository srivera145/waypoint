-- The color of the vehicle's map icon (Keel\App\Models\VehicleIcon::COLORS; the paints are in
-- keel.css). 'brand' is Waypoint's own color, whatever the theme makes of it.
ALTER TABLE vehicles ADD COLUMN icon_color VARCHAR(16) NOT NULL DEFAULT 'brand' AFTER type;
