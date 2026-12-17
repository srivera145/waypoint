-- One question asked in a game. A round a turn prompt cut into is marked interrupted and its
-- question asked again as a new row with the same round_number. outcome stays NULL until the
-- round resolves.
--
-- transcript is the recognized text only, never audio, and is deleted when the game ends.
-- points is what the winner got, so a dispute can take it back. timeout_player_id is a player
-- whose answer was counted wrong only because the answer check timed out: disputing that
-- round awards them the points instead.
CREATE TABLE IF NOT EXISTS game_rounds (
    id INT AUTO_INCREMENT PRIMARY KEY,
    game_id INT NOT NULL,
    trivia_question_id INT NOT NULL,
    round_number SMALLINT UNSIGNED NOT NULL,
    target_player_id INT NULL,
    intro VARCHAR(200) NULL,
    asked_at DATETIME NULL,
    resolved_at DATETIME NULL,
    winner_player_id INT NULL,
    outcome ENUM('correct', 'no_answer', 'skipped', 'interrupted') NULL,
    points INT NOT NULL DEFAULT 0,
    timeout_player_id INT NULL,
    disputed_at DATETIME NULL,
    transcript TEXT NULL,
    FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE,
    FOREIGN KEY (trivia_question_id) REFERENCES trivia_questions(id) ON DELETE RESTRICT,
    FOREIGN KEY (target_player_id) REFERENCES game_players(id) ON DELETE SET NULL,
    FOREIGN KEY (winner_player_id) REFERENCES game_players(id) ON DELETE SET NULL,
    FOREIGN KEY (timeout_player_id) REFERENCES game_players(id) ON DELETE SET NULL,
    INDEX idx_game (game_id, id),
    INDEX idx_question (trivia_question_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
