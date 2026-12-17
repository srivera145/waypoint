-- Development only: what the simulator injected into a drive's Look Ahead (a fake incident,
-- weather warning or fuel gap), as points on the drive's own route. Never written when
-- APP_ENV is production or LOOKAHEAD_SIMULATION is off. Cleared when the drive ends.
ALTER TABLE navigation_sessions ADD COLUMN lookahead_sim_json MEDIUMTEXT NULL;
