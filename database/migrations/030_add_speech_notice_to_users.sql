-- When the user acknowledged that Road Battle's speech recognition sends audio to the
-- browser's speech service (Chrome's runs off the device). Shown once, at game setup.
ALTER TABLE users ADD COLUMN speech_notice_ack_at DATETIME NULL;
