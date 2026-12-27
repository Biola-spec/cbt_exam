-- Preserve every group sitting while allowing an admin-approved retake.
SET @db = DATABASE();

-- Group result finalization records when each subject score was calculated.
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='exam_attempts' AND COLUMN_NAME='score_released_at');
SET @sql = IF(@has_col=0, 'ALTER TABLE exam_attempts ADD COLUMN score_released_at DATETIME NULL AFTER score', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='exam_group_attempts' AND COLUMN_NAME='override_started_at');
SET @sql = IF(@has_col=0, 'ALTER TABLE exam_group_attempts ADD COLUMN override_started_at DATETIME NULL AFTER submitted_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Group attempts are now a history. Keep a fast lookup for a student's latest sitting.
SET @has_idx = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='exam_group_attempts' AND INDEX_NAME='idx_group_attempt_student_history');
SET @sql = IF(@has_idx=0, 'ALTER TABLE exam_group_attempts ADD INDEX idx_group_attempt_student_history (group_id, student_id, id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @old_idx = (SELECT INDEX_NAME FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='exam_group_attempts' AND NON_UNIQUE=0
  GROUP BY INDEX_NAME HAVING COUNT(*)=2
    AND SUM(COLUMN_NAME='group_id')=1 AND SUM(COLUMN_NAME='student_id')=1
  LIMIT 1);
SET @sql = IF(@old_idx IS NULL, 'SELECT 1', CONCAT('ALTER TABLE exam_group_attempts DROP INDEX `', REPLACE(@old_idx,'`','``'), '`'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS exam_group_retake_overrides (
  id INT NOT NULL AUTO_INCREMENT,
  group_id INT NOT NULL,
  student_id INT NOT NULL,
  granted_by INT NULL,
  reason TEXT NOT NULL,
  granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  consumed_at DATETIME NULL,
  revoked_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_group_override_student (student_id, group_id, revoked_at, consumed_at),
  CONSTRAINT fk_group_override_group FOREIGN KEY (group_id) REFERENCES exam_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_override_student FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_override_admin FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
