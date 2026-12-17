-- "Did this place have RV hookups?": one answer per user per stop (answering again replaces it),
-- asked in the driving view only once the vehicle is parked at the stop. A single report never
-- changes a stop: three matching answers from different users, given since the stop was last
-- verified and outnumbering the other answer, do (OvernightStop::applyReports).
CREATE TABLE IF NOT EXISTS overnight_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    overnight_stop_id INT NOT NULL,
    user_id INT NOT NULL,
    has_hookups TINYINT(1) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_stop_user (overnight_stop_id, user_id),
    INDEX idx_user (user_id),
    FOREIGN KEY (overnight_stop_id) REFERENCES overnight_stops(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
