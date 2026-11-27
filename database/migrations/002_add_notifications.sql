USE subiza_db;

CREATE TABLE IF NOT EXISTS notifications (
    notification_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    message VARCHAR(500) NOT NULL,
    link VARCHAR(100) NOT NULL DEFAULT '?page=notifications',
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    related_match_id INT UNSIGNED NULL,
    related_report_id INT UNSIGNED NULL,
    related_claim_id INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_notification_match FOREIGN KEY (related_match_id) REFERENCES matches(match_id) ON DELETE SET NULL,
    CONSTRAINT fk_notification_report FOREIGN KEY (related_report_id) REFERENCES item_reports(report_id) ON DELETE SET NULL,
    CONSTRAINT fk_notification_claim FOREIGN KEY (related_claim_id) REFERENCES claims(claim_id) ON DELETE SET NULL,
    INDEX idx_notification_inbox (user_id, is_read, created_at)
) ENGINE=InnoDB;
