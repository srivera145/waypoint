-- "Keep me signed in" (Keel\Core\RememberMe): a sign-in that outlives the PHP session, for
-- REMEMBER_ME_DAYS (30) after its last use. The cookie holds "selector:validator"; only a
-- SHA-256 of the validator is stored. Each use rotates the validator; the previous one stays
-- valid for a minute (previous_hash, rotated_at) so requests already in flight with it still
-- pass. Signing out deletes the device's row; "Sign out everywhere" deletes all of a user's.
CREATE TABLE IF NOT EXISTS remember_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    selector CHAR(24) NOT NULL,
    validator_hash CHAR(64) NOT NULL,
    previous_hash CHAR(64) NULL,
    rotated_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_remember_selector (selector),
    KEY idx_remember_user (user_id),
    CONSTRAINT fk_remember_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- "Sign out everywhere" bumps this; a session made under an older number is signed out.
ALTER TABLE users ADD COLUMN session_epoch INT UNSIGNED NOT NULL DEFAULT 0;
