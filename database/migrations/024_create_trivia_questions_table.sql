-- Road Battle's question bank, shared by every user so a good question gets asked again.
-- Nothing here identifies a user or a game: who was asked what lives in game_rounds.
--
-- region_key is where a location question belongs: "utah" (anything in the state) or
-- "utah:summit-county"; general questions use "general". anchor_type/anchor_ref say what the
-- question is about: a town ("Park City"), a landmark ("osm:way123"), a road, a place (the
-- state or county), or nothing in particular (general).
--
-- Questions are written by a model and can be wrong. Each player dispute adds to flag_count;
-- at 3 the status becomes flagged and the question is no longer asked. retired is for a
-- person reviewing flagged questions. question_hash keeps the same question from being stored
-- twice.
CREATE TABLE IF NOT EXISTS trivia_questions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    region_key VARCHAR(120) NOT NULL,
    anchor_type ENUM('place', 'town', 'landmark', 'route', 'general') NOT NULL,
    anchor_ref VARCHAR(200) NULL,
    category ENUM('history', 'geography', 'science', 'food', 'sports', 'pop_culture', 'nature') NOT NULL,
    difficulty ENUM('easy', 'medium', 'hard') NOT NULL,
    age_group ENUM('kid', 'teen', 'adult') NOT NULL,
    question VARCHAR(400) NOT NULL,
    answer VARCHAR(120) NOT NULL,
    accepted_answers JSON NOT NULL,
    fact VARCHAR(400) NOT NULL,
    confidence DECIMAL(3,2) NOT NULL,
    times_used INT UNSIGNED NOT NULL DEFAULT 0,
    flag_count INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('active', 'flagged', 'retired') NOT NULL DEFAULT 'active',
    model VARCHAR(80) NOT NULL,
    question_hash CHAR(40) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_question (question_hash),
    INDEX idx_pick (status, region_key, difficulty, age_group),
    INDEX idx_anchor (anchor_type, anchor_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
