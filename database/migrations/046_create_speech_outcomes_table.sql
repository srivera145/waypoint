-- How often speech recognition works, as counts only: no words, no audio, no user. One row per
-- day, where it listened (game answers or Ask), what came of each listen, in the app or a
-- browser, and which microphone:
--   heard           something was recognized and used
--   low_confidence  the recognizer heard speech but wasn't sure of it (or nobody's name was in it)
--   not_heard       the window closed with nothing recognized
CREATE TABLE IF NOT EXISTS speech_outcomes (
    day DATE NOT NULL,
    context ENUM('game', 'ask') NOT NULL,
    outcome ENUM('heard', 'low_confidence', 'not_heard') NOT NULL,
    platform ENUM('app', 'browser') NOT NULL,
    microphone ENUM('bluetooth', 'phone', 'unknown') NOT NULL,
    count INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, context, outcome, platform, microphone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
