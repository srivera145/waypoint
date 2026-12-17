-- The people playing one game. aliases holds nicknames and the ways speech recognition tends
-- to hear the name ("Emilee"). position is the order they were entered. streak counts correct
-- answers in a row; best_streak is the longest this game, for the summary.
CREATE TABLE IF NOT EXISTS game_players (
    id INT AUTO_INCREMENT PRIMARY KEY,
    game_id INT NOT NULL,
    name VARCHAR(40) NOT NULL,
    aliases JSON NOT NULL,
    age_group ENUM('kid', 'teen', 'adult') NOT NULL DEFAULT 'adult',
    score INT NOT NULL DEFAULT 0,
    streak SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    best_streak SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    position TINYINT UNSIGNED NOT NULL,
    FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_position (game_id, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
