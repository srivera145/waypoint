-- Whether the driving view speaks Look Ahead alerts (weather, closures, fuel gaps). On by
-- default; Mute still silences everything.
ALTER TABLE users ADD COLUMN spoken_alerts TINYINT(1) NOT NULL DEFAULT 1;
