-- Who said "that's wrong" about a fact, once per user (so one person can't retire a fact alone),
-- and which facts a user has already heard, so the same fact isn't said to them twice.
CREATE TABLE IF NOT EXISTS fact_flags (
    fact_id INT NOT NULL,
    user_id INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (fact_id, user_id),
    FOREIGN KEY (fact_id) REFERENCES place_facts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fact_plays (
    fact_id INT NOT NULL,
    user_id INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, fact_id),
    FOREIGN KEY (fact_id) REFERENCES place_facts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
