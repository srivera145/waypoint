-- How many Road Battle questions each user has had generated per day (UTC), so generation can
-- be capped (TRIVIA_DAILY_QUESTION_LIMIT). Kept apart from trivia_questions, which is shared
-- and never says who caused a question to exist.
CREATE TABLE IF NOT EXISTS trivia_generation_usage (
    user_id INT NOT NULL,
    day DATE NOT NULL,
    questions INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, day),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
