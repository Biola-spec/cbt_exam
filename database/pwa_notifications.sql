-- Installable web app and student notification storage.
SET @has_exam_score_released_at = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_attempts' AND COLUMN_NAME = 'score_released_at'
);
SET @exam_score_released_at_sql = IF(@has_exam_score_released_at = 0,
    'ALTER TABLE exam_attempts ADD COLUMN score_released_at DATETIME NULL AFTER score',
    'SELECT 1');
PREPARE exam_score_released_at_stmt FROM @exam_score_released_at_sql;
EXECUTE exam_score_released_at_stmt;
DEALLOCATE PREPARE exam_score_released_at_stmt;

CREATE TABLE IF NOT EXISTS pwa_notification_settings (
    setting_key VARCHAR(50) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO pwa_notification_settings (setting_key, setting_value)
VALUES ('installed_at', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'));

CREATE TABLE IF NOT EXISTS admin_announcements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    action_url VARCHAR(512) NULL,
    recipient_type ENUM('all','class','student') NOT NULL DEFAULT 'all',
    recipient_id INT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_admin_announcement_audience (recipient_type, recipient_id, is_active, created_at),
    CONSTRAINT fk_admin_announcement_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS student_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    event_key VARCHAR(191) NOT NULL,
    type ENUM('exam','resit','exam_result','term_result','announcement') NOT NULL,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    action_url VARCHAR(512) NOT NULL DEFAULT 'student/dashboard.php',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME NULL,
    push_sent_at DATETIME NULL,
    UNIQUE KEY uq_student_notification_event (user_id, event_key),
    KEY idx_student_notifications_unread (user_id, read_at, id),
    KEY idx_student_notifications_push (push_sent_at, id),
    CONSTRAINT fk_student_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pwa_push_subscriptions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    endpoint_hash CHAR(64) NOT NULL,
    endpoint_url VARCHAR(2048) NOT NULL,
    public_key VARCHAR(255) NOT NULL,
    auth_secret VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_push_endpoint_hash (endpoint_hash),
    KEY idx_push_subscriptions_user (user_id),
    CONSTRAINT fk_push_subscription_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
